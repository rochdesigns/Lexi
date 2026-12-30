<?php

use App\Models\Money\Account;
use App\Models\Money\CardDetail;
use App\Models\Money\Debt;
use App\Models\Money\DebtPayment;
use App\Models\Money\DebtType;
use App\Models\Money\InterestType;
use App\Models\Money\PaymentPlan;
use App\Models\User;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->debt = Debt::factory()->for($this->user)->create();
});

function paymentPayload(array $overrides = []): array
{
    return ['payment_plan_id' => null, 'date' => '2026-10-05', 'amount' => 1500.25, 'is_extra' => false, ...$overrides];
}

test('a payment is recorded as centavos', function (): void {
    $plan = PaymentPlan::factory()->for($this->debt)->create();

    $this->actingAs($this->user)
        ->post("/money/debts/{$this->debt->id}/payments", paymentPayload(['payment_plan_id' => $plan->id, 'is_extra' => true]))
        ->assertRedirect();

    $payment = DebtPayment::firstOrFail();
    expect($payment->amount)->toBe(150_025)
        ->and($payment->payment_plan_id)->toBe($plan->id)
        ->and($payment->is_extra)->toBeTrue()
        ->and($payment->date->toDateString())->toBe('2026-10-05');
});

test('a payment needs a positive amount and a date', function (): void {
    $this->actingAs($this->user)
        ->post("/money/debts/{$this->debt->id}/payments", paymentPayload(['amount' => 0, 'date' => '']))
        ->assertSessionHasErrors(['amount', 'date']);
});

test('a payment cannot point at another debt\'s plan', function (): void {
    $otherPlan = PaymentPlan::factory()->create();

    $this->actingAs($this->user)
        ->post("/money/debts/{$this->debt->id}/payments", paymentPayload(['payment_plan_id' => $otherPlan->id]))
        ->assertSessionHasErrors('payment_plan_id');

    expect(DebtPayment::count())->toBe(0);
});

test('paying an informal debt brings its balance down and never below zero', function (): void {
    $debt = Debt::factory()->for($this->user)->create(['type' => DebtType::Informal, 'outstanding_balance' => 500_000, 'due_day' => null]);

    $this->actingAs($this->user)->post("/money/debts/{$debt->id}/payments", paymentPayload(['amount' => 2000]));
    expect($debt->fresh()->outstanding_balance)->toBe(300_000);

    $this->actingAs($this->user)->post("/money/debts/{$debt->id}/payments", paymentPayload(['amount' => 9000]));
    expect($debt->fresh()->outstanding_balance)->toBe(0);
});

test('paying a debt with a schedule leaves its balance to the schedule', function (): void {
    $this->actingAs($this->user)->post("/money/debts/{$this->debt->id}/payments", paymentPayload());

    expect($this->debt->fresh()->outstanding_balance)->toBeNull();
});

test('deleting a payment on an informal debt puts the balance back', function (): void {
    $debt = Debt::factory()->for($this->user)->create(['type' => DebtType::Informal, 'outstanding_balance' => 300_000, 'due_day' => null]);
    $payment = $debt->payments()->create(['date' => '2026-10-05', 'amount' => 200_000, 'is_extra' => false]);

    $this->actingAs($this->user)->delete("/money/payments/{$payment->id}")->assertRedirect();

    expect(DebtPayment::count())->toBe(0)->and($debt->fresh()->outstanding_balance)->toBe(500_000);
});

test('other people cannot record or delete payments on my debt', function (): void {
    $stranger = User::factory()->create();
    $payment = $this->debt->payments()->create(['date' => '2026-10-05', 'amount' => 100, 'is_extra' => false]);

    $this->actingAs($stranger)->post("/money/debts/{$this->debt->id}/payments", paymentPayload())->assertForbidden();
    $this->actingAs($stranger)->delete("/money/payments/{$payment->id}")->assertForbidden();

    expect(DebtPayment::count())->toBe(1);
});

test('a payment that names an account takes the amount out of it', function (): void {
    $account = Account::factory()->for($this->user)->create(['balance' => 500_000]);

    $this->actingAs($this->user)
        ->post("/money/debts/{$this->debt->id}/payments", paymentPayload(['account_id' => $account->id]))
        ->assertRedirect();

    expect(DebtPayment::firstOrFail()->account_id)->toBe($account->id)
        ->and($account->fresh()->balance)->toBe(500_000 - 150_025);
});

test('a payment without an account leaves every account alone', function (): void {
    $account = Account::factory()->for($this->user)->create(['balance' => 500_000]);

    $this->actingAs($this->user)->post("/money/debts/{$this->debt->id}/payments", paymentPayload());

    expect($account->fresh()->balance)->toBe(500_000);
});

test('a payment cannot be paid from another person\'s account', function (): void {
    $account = Account::factory()->create(['balance' => 500_000]);

    $this->actingAs($this->user)
        ->post("/money/debts/{$this->debt->id}/payments", paymentPayload(['account_id' => $account->id]))
        ->assertSessionHasErrors('account_id');

    expect(DebtPayment::count())->toBe(0)->and($account->fresh()->balance)->toBe(500_000);
});

test('deleting a payment puts the amount back in the account it came from', function (): void {
    $account = Account::factory()->for($this->user)->create(['balance' => 300_000]);
    $payment = $this->debt->payments()->create(['account_id' => $account->id, 'date' => '2026-10-05', 'amount' => 200_000, 'is_extra' => false]);

    $this->actingAs($this->user)->delete("/money/payments/{$payment->id}")->assertRedirect();

    expect(DebtPayment::count())->toBe(0)->and($account->fresh()->balance)->toBe(500_000);
});

function cardOwing(User $user, int $revolving): Debt
{
    $card = Debt::factory()->for($user)->create(['type' => DebtType::CreditCard, 'interest_type' => InterestType::Revolving, 'due_day' => 4]);
    CardDetail::factory()->for($card)->create(['statement_day' => 14, 'credit_limit' => 1_000_000, 'revolving_balance' => $revolving]);

    return $card;
}

test('paying a card in full clears its balance and the limit used', function (): void {
    $this->travelTo(Carbon::parse('2026-12-30'));
    $card = cardOwing($this->user, 800_000);

    $this->actingAs($this->user)->post("/money/debts/{$card->id}/payments", paymentPayload(['date' => '2026-12-30', 'amount' => 8000]))->assertRedirect();

    $this->actingAs($this->user)->get('/money/debts')->assertInertia(fn ($page) => $page
        ->where('debts', fn ($debts): bool => collect($debts)->firstWhere('id', $card->id)['card']['utilization'] == 0
            && collect($debts)->firstWhere('id', $card->id)['totalRemaining'] === 0));
});

test('paying part of a card lowers its balance, and paying more never takes it below zero', function (): void {
    $this->travelTo(Carbon::parse('2026-12-30'));
    $card = cardOwing($this->user, 800_000);

    $this->actingAs($this->user)->post("/money/debts/{$card->id}/payments", paymentPayload(['date' => '2026-12-30', 'amount' => 3000]));
    expect($card->cardDetail()->first()->revolving_balance)->toBe(500_000);

    $this->actingAs($this->user)->post("/money/debts/{$card->id}/payments", paymentPayload(['date' => '2026-12-30', 'amount' => 9000]));
    expect($card->cardDetail()->first()->revolving_balance)->toBe(0)
        ->and(DebtPayment::latest('id')->first()->balance_reduction)->toBe(500_000);
});

test('an installment payment or one the last statement already counted leaves the card balance alone', function (): void {
    $this->travelTo(Carbon::parse('2026-12-30'));
    $card = cardOwing($this->user, 800_000);
    $plan = PaymentPlan::factory()->for($card)->create();

    $this->actingAs($this->user)->post("/money/debts/{$card->id}/payments", paymentPayload(['date' => '2026-12-30', 'payment_plan_id' => $plan->id]));
    $this->actingAs($this->user)->post("/money/debts/{$card->id}/payments", paymentPayload(['date' => '2026-12-14']));

    expect(DebtPayment::count())->toBe(2)->and($card->cardDetail()->first()->revolving_balance)->toBe(800_000);
});

test('deleting a card payment puts back only what it took off', function (): void {
    $this->travelTo(Carbon::parse('2026-12-30'));
    $card = cardOwing($this->user, 800_000);
    $this->actingAs($this->user)->post("/money/debts/{$card->id}/payments", paymentPayload(['date' => '2026-12-30', 'amount' => 9000]));

    $this->actingAs($this->user)->delete('/money/payments/'.DebtPayment::firstOrFail()->id)->assertRedirect();
    expect($card->cardDetail()->first()->revolving_balance)->toBe(800_000);

    $earlier = $card->payments()->create(['date' => '2026-12-30', 'amount' => 100_000, 'is_extra' => false]);
    $this->actingAs($this->user)->delete("/money/payments/{$earlier->id}");
    expect($card->cardDetail()->first()->revolving_balance)->toBe(800_000);
});

test('deleting a card payment from before a newer statement leaves the new balance alone', function (): void {
    $this->travelTo(Carbon::parse('2026-12-30'));
    $card = cardOwing($this->user, 800_000);
    $this->actingAs($this->user)->post("/money/debts/{$card->id}/payments", paymentPayload(['date' => '2026-12-30', 'amount' => 8000]));

    $this->travelTo(Carbon::parse('2027-01-20'));
    $card->cardDetail()->first()->update(['revolving_balance' => 50_000]);
    $this->actingAs($this->user)->delete('/money/payments/'.DebtPayment::firstOrFail()->id);

    expect($card->cardDetail()->first()->revolving_balance)->toBe(50_000);
});
