<?php

use App\Mcp\Servers\MoneyServer;
use App\Mcp\Tools\Money\Write\AddDebtPlan;
use App\Mcp\Tools\Money\Write\AdjustAccountBalance;
use App\Mcp\Tools\Money\Write\CreateBill;
use App\Mcp\Tools\Money\Write\CreateDebt;
use App\Mcp\Tools\Money\Write\DeleteBill;
use App\Mcp\Tools\Money\Write\DeleteDebt;
use App\Mcp\Tools\Money\Write\DeleteDebtPlan;
use App\Mcp\Tools\Money\Write\DeleteTransaction;
use App\Mcp\Tools\Money\Write\RecordDebtPayment;
use App\Mcp\Tools\Money\Write\RecordTransaction;
use App\Mcp\Tools\Money\Write\UpdateBill;
use App\Mcp\Tools\Money\Write\UpdateDebt;
use App\Mcp\Tools\Money\Write\UpdateDebtPlan;
use App\Mcp\Tools\Money\Write\UpdateTransaction;
use App\Models\Money\Account;
use App\Models\Money\Bill;
use App\Models\Money\CardDetail;
use App\Models\Money\CustomCategory;
use App\Models\Money\Debt;
use App\Models\Money\DebtPayment;
use App\Models\Money\DebtType;
use App\Models\Money\IncomeSource;
use App\Models\Money\PaymentPlan;
use App\Models\Money\Transaction;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

beforeEach(function (): void {
    $keys = passportTestKeys();

    config(['passport.private_key' => $keys['private'], 'passport.public_key' => $keys['public']]);
});

/**
 * @param  array<int, string>  $scopes
 */
function signedIn(array $scopes = ['mcp:use', 'mcp:write']): User
{
    $user = Passport::actingAs(User::factory()->create(), $scopes, 'api');

    return $user;
}

test('a read-only token is not offered the write tools', function (): void {
    signedIn(['mcp:use']);

    $this->postJson('/mcp/money', rpc('tools/list'))
        ->assertOk()
        ->assertSee('list_accounts')
        ->assertDontSee(['record_transaction', 'record_debt_payment', 'update_transaction', 'update_debt', 'delete_debt', 'create_bill', 'update_bill', 'delete_bill', 'add_debt_plan', 'update_debt_plan', 'delete_debt_plan', 'adjust_account_balance', 'delete_transaction']);
});

test('a token with the write scope is offered the write tools', function (): void {
    signedIn();

    $this->postJson('/mcp/money', rpc('tools/list'))
        ->assertOk()
        ->assertSee(['record_transaction', 'record_debt_payment', 'update_transaction']);
});

test('a read-only token cannot call a write tool by name', function (): void {
    $user = signedIn(['mcp:use']);
    $account = Account::factory()->for($user)->create(['balance' => 100_000]);

    $this->postJson('/mcp/money', rpc('tools/call', [
        'name' => 'record_transaction',
        'arguments' => ['amountCentavos' => 5_000, 'category' => 'food', 'accountId' => $account->id],
    ]))->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($account->fresh()->balance)->toBe(100_000)->and($user->transactions()->count())->toBe(0);
});

test('recording an expense adds the entry and takes it from the account', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 100_000]);

    $this->postJson('/mcp/money', rpc('tools/call', [
        'name' => 'record_transaction',
        'arguments' => ['amountCentavos' => 25_050, 'category' => 'food', 'accountId' => $account->id, 'note' => 'Lunch', 'date' => '2026-10-01'],
    ]))->assertOk()
        ->assertJsonPath('result.structuredContent.transaction.amount', 25_050)
        ->assertJsonPath('result.structuredContent.accountBalanceAfter', 74_950);

    expect($account->fresh()->balance)->toBe(74_950);
    $this->assertDatabaseHas('transactions', ['user_id' => $user->id, 'kind' => 'expense', 'amount' => 25_050, 'category' => 'food', 'source' => 'manual', 'note' => 'Lunch']);
});

test('recording income adds to the account and can settle an income source', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 10_000]);
    $source = IncomeSource::factory()->for($user)->create();

    $this->postJson('/mcp/money', rpc('tools/call', [
        'name' => 'record_transaction',
        'arguments' => ['kind' => 'income', 'amountCentavos' => 500_000, 'accountId' => $account->id, 'incomeSourceId' => $source->id],
    ]))->assertOk()->assertJsonPath('result.structuredContent.accountBalanceAfter', 510_000);

    $this->assertDatabaseHas('transactions', ['user_id' => $user->id, 'kind' => 'income', 'category' => 'income', 'income_source_id' => $source->id]);
});

test('recording a transfer moves money between two accounts', function (): void {
    $user = signedIn();
    $from = Account::factory()->for($user)->create(['balance' => 100_000]);
    $to = Account::factory()->for($user)->create(['balance' => 5_000]);

    $this->postJson('/mcp/money', rpc('tools/call', [
        'name' => 'record_transaction',
        'arguments' => ['kind' => 'transfer', 'amountCentavos' => 40_000, 'accountId' => $from->id, 'toAccountId' => $to->id, 'note' => 'Top up'],
    ]))->assertOk()
        ->assertJsonPath('result.structuredContent.accountBalanceAfter', 60_000)
        ->assertJsonPath('result.structuredContent.toAccountBalanceAfter', 45_000)
        ->assertJsonPath('result.structuredContent.transaction.toAccountId', $to->id);

    expect($from->fresh()->balance)->toBe(60_000)->and($to->fresh()->balance)->toBe(45_000);
    $this->assertDatabaseHas('transactions', ['user_id' => $user->id, 'kind' => 'transfer', 'category' => 'transfer', 'account_id' => $from->id, 'to_account_id' => $to->id, 'amount' => 40_000]);
});

test('a bad transfer is rejected and nothing moves', function (array $arguments): void {
    $user = signedIn();
    $from = Account::factory()->for($user)->create(['balance' => 10_000]);
    $to = Account::factory()->for($user)->create(['balance' => 10_000]);
    $card = Debt::factory()->for($user)->create(['type' => DebtType::CreditCard]);
    $arguments = array_map(fn ($value) => match ($value) {
        'FROM' => $from->id,
        'TO' => $to->id,
        'CARD' => $card->id,
        default => $value,
    }, ['kind' => 'transfer', 'amountCentavos' => 100, ...$arguments]);

    $this->postJson('/mcp/money', rpc('tools/call', ['name' => 'record_transaction', 'arguments' => $arguments]))
        ->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($user->transactions()->count())->toBe(0)
        ->and($from->fresh()->balance)->toBe(10_000)
        ->and($to->fresh()->balance)->toBe(10_000);
})->with([
    'the same account on both sides' => [['accountId' => 'FROM', 'toAccountId' => 'FROM']],
    'no destination' => [['accountId' => 'FROM']],
    'no source' => [['toAccountId' => 'TO']],
    'a category' => [['accountId' => 'FROM', 'toAccountId' => 'TO', 'category' => 'food']],
    'a card' => [['accountId' => 'FROM', 'toAccountId' => 'TO', 'debtId' => 'CARD']],
]);

test('an expense or income cannot carry a destination account', function (): void {
    $user = signedIn();
    $from = Account::factory()->for($user)->create(['balance' => 10_000]);
    $to = Account::factory()->for($user)->create(['balance' => 10_000]);

    foreach ([
        ['amountCentavos' => 100, 'category' => 'food', 'accountId' => $from->id, 'toAccountId' => $to->id],
        ['kind' => 'income', 'amountCentavos' => 100, 'accountId' => $from->id, 'toAccountId' => $to->id],
    ] as $arguments) {
        $this->postJson('/mcp/money', rpc('tools/call', ['name' => 'record_transaction', 'arguments' => $arguments]))
            ->assertOk()->assertJsonMissingPath('result.structuredContent');
    }

    expect($user->transactions()->count())->toBe(0)->and($to->fresh()->balance)->toBe(10_000);
});

test('an expense can be charged to a card, which leaves account balances alone', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 10_000]);
    $card = Debt::factory()->for($user)->create(['type' => DebtType::CreditCard]);

    $this->postJson('/mcp/money', rpc('tools/call', [
        'name' => 'record_transaction',
        'arguments' => ['amountCentavos' => 3_000, 'category' => 'shopping', 'debtId' => $card->id],
    ]))->assertOk();

    expect($account->fresh()->balance)->toBe(10_000);
    $this->assertDatabaseHas('transactions', ['debt_id' => $card->id, 'amount' => 3_000]);
});

test('bad input is rejected and nothing is written', function (array $arguments): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 10_000]);
    $card = Debt::factory()->for($user)->create(['type' => DebtType::CreditCard]);
    $arguments = array_map(fn ($value) => $value === 'ACCOUNT' ? $account->id : ($value === 'CARD' ? $card->id : $value), $arguments);

    $this->postJson('/mcp/money', rpc('tools/call', ['name' => 'record_transaction', 'arguments' => $arguments]))
        ->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($user->transactions()->count())->toBe(0)->and($account->fresh()->balance)->toBe(10_000);
})->with([
    'zero amount' => [['amountCentavos' => 0, 'category' => 'food', 'accountId' => 'ACCOUNT']],
    'unknown category' => [['amountCentavos' => 100, 'category' => 'yachts', 'accountId' => 'ACCOUNT']],
    'the income category on an expense' => [['amountCentavos' => 100, 'category' => 'income', 'accountId' => 'ACCOUNT']],
    'no account or card' => [['amountCentavos' => 100, 'category' => 'food']],
    'both account and card' => [['amountCentavos' => 100, 'category' => 'food', 'accountId' => 'ACCOUNT', 'debtId' => 'CARD']],
    'income without an account' => [['kind' => 'income', 'amountCentavos' => 100]],
    'a category on income' => [['kind' => 'income', 'amountCentavos' => 100, 'accountId' => 'ACCOUNT', 'category' => 'food']],
]);

test('another user\'s account, card, income source and debt cannot be used', function (): void {
    $user = signedIn();
    $mine = Account::factory()->for($user)->create(['balance' => 10_000]);
    $other = User::factory()->create();
    $account = Account::factory()->for($other)->create(['balance' => 10_000]);
    $card = Debt::factory()->for($other)->create(['type' => DebtType::CreditCard]);
    $source = IncomeSource::factory()->for($other)->create();
    $loan = Debt::factory()->for($other)->create(['outstanding_balance' => 50_000]);

    foreach ([
        ['record_transaction', ['amountCentavos' => 100, 'category' => 'food', 'accountId' => $account->id]],
        ['record_transaction', ['amountCentavos' => 100, 'category' => 'food', 'debtId' => $card->id]],
        ['record_transaction', ['kind' => 'income', 'amountCentavos' => 100, 'accountId' => $account->id]],
        ['record_transaction', ['kind' => 'transfer', 'amountCentavos' => 100, 'accountId' => $account->id, 'toAccountId' => $mine->id]],
        ['record_transaction', ['kind' => 'transfer', 'amountCentavos' => 100, 'accountId' => $mine->id, 'toAccountId' => $account->id]],
        ['record_debt_payment', ['amountCentavos' => 100, 'debtId' => $loan->id]],
    ] as [$name, $arguments]) {
        $this->postJson('/mcp/money', rpc('tools/call', ['name' => $name, 'arguments' => $arguments]))
            ->assertOk()->assertJsonMissingPath('result.structuredContent');
    }

    expect($account->fresh()->balance)->toBe(10_000)
        ->and($loan->fresh()->outstanding_balance)->toBe(50_000)
        ->and($other->transactions()->count())->toBe(0)
        ->and($loan->payments()->count())->toBe(0);
});

test('recording a debt payment adds history and lowers an informal debt\'s balance', function (): void {
    $user = signedIn();
    $debt = Debt::factory()->for($user)->create(['type' => DebtType::Informal, 'outstanding_balance' => 50_000]);

    $this->postJson('/mcp/money', rpc('tools/call', [
        'name' => 'record_debt_payment',
        'arguments' => ['debtId' => $debt->id, 'amountCentavos' => 20_000, 'isExtra' => true, 'date' => '2026-10-02'],
    ]))->assertOk()
        ->assertJsonPath('result.structuredContent.payment.amount', 20_000)
        ->assertJsonPath('result.structuredContent.outstandingBalanceAfter', 30_000);

    $this->assertDatabaseHas('debt_payments', ['debt_id' => $debt->id, 'amount' => 20_000, 'is_extra' => true]);
    expect($debt->payments()->first()->date->toDateString())->toBe('2026-10-02');
});

test('recording a debt payment from an account takes it out of that account', function (): void {
    $user = signedIn();
    $debt = Debt::factory()->for($user)->create(['type' => DebtType::CreditCard]);
    $account = Account::factory()->for($user)->create(['balance' => 100_000]);

    $this->postJson('/mcp/money', rpc('tools/call', [
        'name' => 'record_debt_payment',
        'arguments' => ['debtId' => $debt->id, 'amountCentavos' => 40_000, 'accountId' => $account->id],
    ]))->assertOk()->assertJsonPath('result.structuredContent.payment.accountId', $account->id);

    expect($account->fresh()->balance)->toBe(60_000);
});

test('a debt payment cannot be paid from another user\'s account', function (): void {
    $user = signedIn();
    $debt = Debt::factory()->for($user)->create(['type' => DebtType::CreditCard]);
    $account = Account::factory()->create(['balance' => 100_000]);

    $this->postJson('/mcp/money', rpc('tools/call', [
        'name' => 'record_debt_payment',
        'arguments' => ['debtId' => $debt->id, 'amountCentavos' => 40_000, 'accountId' => $account->id],
    ]))->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($account->fresh()->balance)->toBe(100_000)->and($debt->payments()->count())->toBe(0);
});

test('the recording tools are annotated as additive, never destructive', function (string $tool): void {
    expect((new $tool)->toArray()['annotations'])->toMatchArray(['destructiveHint' => false, 'idempotentHint' => false])
        ->not->toHaveKey('readOnlyHint');
})->with([RecordTransaction::class, RecordDebtPayment::class, CreateDebt::class, CreateBill::class, AddDebtPlan::class]);

test('adjusting a balance is annotated as additive and safe to repeat', function (): void {
    expect((new AdjustAccountBalance)->toArray()['annotations'])->toMatchArray(['destructiveHint' => false, 'idempotentHint' => true]);
});

test('the edit and delete tools are annotated as destructive and idempotent', function (string $tool): void {
    expect((new $tool)->toArray()['annotations'])->toMatchArray(['destructiveHint' => true, 'idempotentHint' => true])
        ->not->toHaveKey('readOnlyHint');
})->with([UpdateTransaction::class, UpdateDebt::class, DeleteDebt::class, UpdateBill::class, DeleteBill::class, UpdateDebtPlan::class, DeleteDebtPlan::class, DeleteTransaction::class]);

test('the server exposes exactly the reviewed write tools, and none of them is also a read tool', function (): void {
    $names = collect(MoneyServer::WRITE_TOOLS)->map(fn (string $tool): string => (new $tool)->name())->sort()->values()->all();

    expect($names)->toBe(['add_debt_plan', 'adjust_account_balance', 'create_bill', 'create_debt', 'delete_bill', 'delete_debt', 'delete_debt_plan', 'delete_transaction', 'record_debt_payment', 'record_transaction', 'update_bill', 'update_debt', 'update_debt_plan', 'update_transaction'])
        ->and(array_intersect(MoneyServer::TOOLS, MoneyServer::WRITE_TOOLS))->toBe([])
        ->and(MoneyServer::WRITE_TOOLS)->toBe([RecordTransaction::class, RecordDebtPayment::class, CreateDebt::class, UpdateTransaction::class, UpdateDebt::class, DeleteDebt::class, CreateBill::class, UpdateBill::class, DeleteBill::class, AddDebtPlan::class, UpdateDebtPlan::class, DeleteDebtPlan::class, AdjustAccountBalance::class, DeleteTransaction::class]);
});

/**
 * @param  array<string, mixed>  $arguments
 */
function createDebt(mixed $test, array $arguments): TestResponse
{
    return $test->postJson('/mcp/money', rpc('tools/call', ['name' => 'create_debt', 'arguments' => $arguments]));
}

test('an informal debt is created with its balance', function (): void {
    $user = signedIn();

    createDebt($this, [
        'name' => 'Loan from Ate Mia', 'type' => 'informal', 'interestType' => 'none',
        'outstandingBalanceCentavos' => 1_500_050, 'targetPayoffDate' => '2027-06-30',
    ])->assertOk()->assertJsonPath('result.structuredContent.debt.name', 'Loan from Ate Mia');

    $debt = $user->debts()->firstOrFail();
    expect($debt->type)->toBe(DebtType::Informal)->and($debt->outstanding_balance)->toBe(1_500_050);
});

test('a loan is created with its first payment plan', function (): void {
    $user = signedIn();

    createDebt($this, [
        'name' => 'Car loan', 'type' => 'loan', 'interestType' => 'amortized', 'monthlyInterestRate' => 1.2, 'dueDay' => 15,
        'plan' => ['totalMonths' => 36, 'startMonth' => '2026-10', 'principalCentavos' => 36_000_000],
    ])->assertOk();

    $plan = $user->debts()->firstOrFail()->paymentPlans()->firstOrFail();
    expect($plan->total_months)->toBe(36)->and($plan->principal)->toBe(36_000_000)->and($plan->monthly_amount)->toBeGreaterThan(0);
});

test('a buy-now-pay-later debt is created with its plan', function (): void {
    $user = signedIn();

    createDebt($this, [
        'name' => 'Shopee SPayLater', 'type' => 'bnpl', 'interestType' => 'none', 'dueDay' => 10,
        'plan' => ['totalMonths' => 3, 'startMonth' => '2026-10', 'monthlyAmountCentavos' => 100_000],
    ])->assertOk();

    expect($user->debts()->firstOrFail()->paymentPlans()->firstOrFail()->monthly_amount)->toBe(100_000);
});

test('a credit card is created with its details and installments', function (): void {
    $user = signedIn();

    createDebt($this, [
        'name' => 'BDO Mastercard', 'type' => 'credit_card', 'interestType' => 'revolving', 'monthlyInterestRate' => 3.5, 'dueDay' => 28,
        'creditLimitCentavos' => 10_000_000, 'statementDay' => 8, 'totalDueCentavos' => 2_000_000,
        'installments' => [['description' => 'Laptop', 'monthlyAmountCentavos' => 500_000, 'startMonth' => '2025-01', 'endMonth' => '2027-12']],
    ])->assertOk();

    $card = $user->debts()->with(['cardDetail', 'paymentPlans'])->firstOrFail();
    expect($card->cardDetail->credit_limit)->toBe(10_000_000)
        ->and($card->cardDetail->statement_day)->toBe(8)
        ->and($card->paymentPlans)->toHaveCount(1);
});

test('a read-only token cannot create a debt', function (): void {
    $user = signedIn(['mcp:use']);

    createDebt($this, ['name' => 'X', 'type' => 'informal', 'interestType' => 'none', 'outstandingBalanceCentavos' => 100])
        ->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($user->debts()->count())->toBe(0);
});

test('a debt that breaks its type\'s rules is rejected and nothing is written', function (array $arguments): void {
    $user = signedIn();

    createDebt($this, $arguments)->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($user->debts()->count())->toBe(0);
})->with([
    'informal without a balance' => [['name' => 'X', 'type' => 'informal', 'interestType' => 'none']],
    'unknown type' => [['name' => 'X', 'type' => 'mortgage', 'interestType' => 'none', 'dueDay' => 1]],
    'amortized without a rate' => [['name' => 'X', 'type' => 'loan', 'interestType' => 'amortized', 'dueDay' => 1, 'plan' => ['totalMonths' => 12, 'startMonth' => '2026-10', 'principalCentavos' => 100_000]]],
    'a loan without a plan' => [['name' => 'X', 'type' => 'loan', 'interestType' => 'none', 'dueDay' => 1]],
    'a card without its limit' => [['name' => 'X', 'type' => 'credit_card', 'interestType' => 'revolving', 'monthlyInterestRate' => 3, 'dueDay' => 1, 'statementDay' => 5, 'revolvingBalanceCentavos' => 0]],
    'a non-informal debt without a due day' => [['name' => 'X', 'type' => 'bnpl', 'interestType' => 'none', 'plan' => ['totalMonths' => 3, 'startMonth' => '2026-10', 'monthlyAmountCentavos' => 100]]],
]);

test('recording an expense against a bill uses the bill\'s account', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 100_000]);
    $bill = Bill::factory()->for($user)->create(['account_id' => $account->id]);

    $this->postJson('/mcp/money', rpc('tools/call', [
        'name' => 'record_transaction',
        'arguments' => ['amountCentavos' => 20_000, 'category' => 'home', 'billId' => $bill->id, 'date' => '2026-10-01'],
    ]))->assertOk()
        ->assertJsonPath('result.structuredContent.transaction.billId', $bill->id)
        ->assertJsonPath('result.structuredContent.accountBalanceAfter', 80_000);

    $this->assertDatabaseHas('transactions', ['user_id' => $user->id, 'bill_id' => $bill->id, 'account_id' => $account->id]);
});

test('a bill with no account needs an account or card to be recorded', function (): void {
    $user = signedIn();
    $bill = Bill::factory()->for($user)->create();

    $this->postJson('/mcp/money', rpc('tools/call', [
        'name' => 'record_transaction',
        'arguments' => ['amountCentavos' => 20_000, 'category' => 'home', 'billId' => $bill->id],
    ]))->assertOk()->assertJsonPath('result.isError', true);

    expect($user->transactions()->count())->toBe(0);
});

test('an expense can be recorded in one of the user\'s own categories', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 10_000]);
    $category = CustomCategory::factory()->for($user)->create(['name' => 'Pets']);

    $this->postJson('/mcp/money', rpc('tools/call', [
        'name' => 'record_transaction',
        'arguments' => ['amountCentavos' => 1_000, 'customCategoryId' => $category->id, 'accountId' => $account->id],
    ]))->assertOk()
        ->assertJsonPath('result.structuredContent.transaction.customCategoryId', $category->id)
        ->assertJsonPath('result.structuredContent.transaction.customCategoryName', 'Pets');

    $this->assertDatabaseHas('transactions', ['user_id' => $user->id, 'category' => 'other', 'custom_category_id' => $category->id]);
});

test('another user\'s custom category cannot be used', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 10_000]);
    $category = CustomCategory::factory()->create();

    $this->postJson('/mcp/money', rpc('tools/call', [
        'name' => 'record_transaction',
        'arguments' => ['amountCentavos' => 1_000, 'customCategoryId' => $category->id, 'accountId' => $account->id],
    ]))->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($user->transactions()->count())->toBe(0);
});

/**
 * @param  array<string, mixed>  $arguments
 */
function updateTransaction(mixed $test, array $arguments): TestResponse
{
    return $test->postJson('/mcp/money', rpc('tools/call', ['name' => 'update_transaction', 'arguments' => $arguments]));
}

test('editing an expense\'s amount moves the difference in the account', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 75_000]);
    $transaction = Transaction::factory()->for($user)->create(['account_id' => $account->id, 'amount' => 25_000, 'note' => 'Lunch', 'date' => '2026-10-01']);

    updateTransaction($this, ['transactionId' => $transaction->id, 'amountCentavos' => 30_000])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.transaction.amount', 30_000)
        ->assertJsonPath('result.structuredContent.transaction.note', 'Lunch')
        ->assertJsonPath('result.structuredContent.accounts.0.balance', 70_000);

    expect($account->fresh()->balance)->toBe(70_000)
        ->and($transaction->fresh()->date->toDateString())->toBe('2026-10-01');
});

test('an expense can be moved to a custom category and back to a built-in one', function (): void {
    $user = signedIn();
    $transaction = Transaction::factory()->for($user)->create(['account_id' => Account::factory()->for($user)]);
    $category = CustomCategory::factory()->for($user)->create();

    updateTransaction($this, ['transactionId' => $transaction->id, 'customCategoryId' => $category->id])->assertOk();
    expect($transaction->fresh())->category->value->toBe('other')->custom_category_id->toBe($category->id);

    updateTransaction($this, ['transactionId' => $transaction->id, 'category' => 'transport'])->assertOk();
    expect($transaction->fresh())->category->value->toBe('transport')->custom_category_id->toBeNull();
});

test('moving an expense from an account to a card puts the money back in the account', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 75_000]);
    $card = Debt::factory()->for($user)->create(['type' => DebtType::CreditCard]);
    $transaction = Transaction::factory()->for($user)->create(['account_id' => $account->id, 'amount' => 25_000]);

    updateTransaction($this, ['transactionId' => $transaction->id, 'debtId' => $card->id])->assertOk();

    expect($account->fresh()->balance)->toBe(100_000)
        ->and($transaction->fresh())->account_id->toBeNull()->debt_id->toBe($card->id);
});

test('editing a transfer moves both sides', function (): void {
    $user = signedIn();
    $from = Account::factory()->for($user)->create(['balance' => 60_000]);
    $to = Account::factory()->for($user)->create(['balance' => 45_000]);
    $other = Account::factory()->for($user)->create(['balance' => 0]);
    $transaction = Transaction::factory()->for($user)->create([
        'kind' => 'transfer', 'category' => 'transfer', 'amount' => 40_000, 'account_id' => $from->id, 'to_account_id' => $to->id,
    ]);

    updateTransaction($this, ['transactionId' => $transaction->id, 'toAccountId' => $other->id, 'amountCentavos' => 10_000])->assertOk();

    expect($from->fresh()->balance)->toBe(90_000)
        ->and($to->fresh()->balance)->toBe(5_000)
        ->and($other->fresh()->balance)->toBe(10_000);
});

test('a note can be cleared', function (): void {
    $user = signedIn();
    $transaction = Transaction::factory()->for($user)->create(['account_id' => Account::factory()->for($user), 'note' => 'Lunch']);

    updateTransaction($this, ['transactionId' => $transaction->id, 'note' => null])->assertOk();

    expect($transaction->fresh()->note)->toBeNull();
});

test('a bad edit is rejected and nothing changes', function (array $arguments): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 75_000]);
    $theirs = Account::factory()->create();
    $transaction = Transaction::factory()->for($user)->create(['account_id' => $account->id, 'amount' => 25_000, 'category' => 'food']);
    $arguments = array_map(fn ($value) => $value === 'THEIRS' ? $theirs->id : $value, ['transactionId' => $transaction->id, ...$arguments]);

    updateTransaction($this, $arguments)->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($account->fresh()->balance)->toBe(75_000)
        ->and($transaction->fresh())->amount->toBe(25_000)->category->value->toBe('food');
})->with([
    'zero amount' => [['amountCentavos' => 0]],
    'unknown category' => [['category' => 'yachts']],
    'another user\'s account' => [['accountId' => 'THEIRS']],
    'a destination on an expense' => [['toAccountId' => 'THEIRS']],
    'no account or card left' => [['accountId' => null]],
]);

test('another user\'s transaction cannot be edited', function (): void {
    signedIn();
    $other = User::factory()->create();
    $account = Account::factory()->for($other)->create(['balance' => 75_000]);
    $transaction = Transaction::factory()->for($other)->create(['account_id' => $account->id, 'amount' => 25_000]);

    updateTransaction($this, ['transactionId' => $transaction->id, 'amountCentavos' => 1])
        ->assertOk()->assertJsonPath('result.isError', true);

    expect($transaction->fresh()->amount)->toBe(25_000)->and($account->fresh()->balance)->toBe(75_000);
});

test('a balance adjustment cannot be edited', function (): void {
    $user = signedIn();
    $transaction = Transaction::factory()->for($user)->create([
        'kind' => 'adjustment_increase', 'category' => 'adjustment', 'account_id' => Account::factory()->for($user), 'amount' => 25_000,
    ]);

    updateTransaction($this, ['transactionId' => $transaction->id, 'amountCentavos' => 1])
        ->assertOk()->assertJsonPath('result.isError', true);

    expect($transaction->fresh()->amount)->toBe(25_000);
});

test('a read-only token cannot edit a transaction', function (): void {
    $user = signedIn(['mcp:use']);
    $transaction = Transaction::factory()->for($user)->create(['account_id' => Account::factory()->for($user), 'amount' => 25_000]);

    updateTransaction($this, ['transactionId' => $transaction->id, 'amountCentavos' => 1])
        ->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($transaction->fresh()->amount)->toBe(25_000);
});

/**
 * @param  array<string, mixed>  $arguments
 */
function callMoneyTool(mixed $test, string $tool, array $arguments): TestResponse
{
    return $test->postJson('/mcp/money', rpc('tools/call', ['name' => $tool, 'arguments' => $arguments]));
}

test('an edit changes only the debt fields it names', function (): void {
    $user = signedIn();
    $debt = Debt::factory()->for($user)->create(['type' => DebtType::Informal, 'interest_type' => 'none', 'outstanding_balance' => 500_000, 'lender' => 'Ate Mia', 'notes' => 'old']);

    callMoneyTool($this, 'update_debt', ['debtId' => $debt->id, 'outstandingBalanceCentavos' => 300_050, 'notes' => null])
        ->assertOk()->assertJsonPath('result.structuredContent.debt.id', $debt->id);

    $debt->refresh();
    expect($debt->outstanding_balance)->toBe(300_050)
        ->and($debt->notes)->toBeNull()
        ->and($debt->lender)->toBe('Ate Mia');
});

test('a card edit keeps its card details and changes the one named', function (): void {
    $user = signedIn();

    callMoneyTool($this, 'create_debt', [
        'name' => 'BDO', 'type' => 'credit_card', 'interestType' => 'revolving', 'monthlyInterestRate' => 3.5, 'dueDay' => 28,
        'creditLimitCentavos' => 10_000_000, 'statementDay' => 8, 'revolvingBalanceCentavos' => 1_000_000,
    ])->assertOk();
    $card = $user->debts()->firstOrFail();

    callMoneyTool($this, 'update_debt', ['debtId' => $card->id, 'creditLimitCentavos' => 15_000_000, 'status' => 'paid_off'])->assertOk();

    $card->refresh()->load('cardDetail');
    expect($card->cardDetail->credit_limit)->toBe(15_000_000)
        ->and($card->cardDetail->revolving_balance)->toBe(1_000_000)
        ->and($card->cardDetail->statement_day)->toBe(8)
        ->and($card->status->value)->toBe('paid_off');
});

test('an edit that breaks the debt\'s rules is rejected and nothing changes', function (): void {
    $user = signedIn();
    $debt = Debt::factory()->for($user)->create(['type' => DebtType::Informal, 'interest_type' => 'none', 'outstanding_balance' => 500_000]);

    callMoneyTool($this, 'update_debt', ['debtId' => $debt->id, 'interestType' => 'amortized'])
        ->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($debt->fresh()->interest_type->value)->toBe('none');
});

test('another user\'s debt cannot be edited or deleted', function (string $tool): void {
    signedIn();
    $debt = Debt::factory()->create(['name' => 'Theirs']);

    callMoneyTool($this, $tool, ['debtId' => $debt->id])->assertOk()->assertJsonPath('result.isError', true);

    expect($debt->fresh())->not->toBeNull()->and($debt->fresh()->name)->toBe('Theirs');
})->with(['update_debt', 'delete_debt']);

test('deleting a debt puts its payments back into their accounts', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 100_000]);
    $debt = Debt::factory()->for($user)->create(['type' => DebtType::CreditCard]);

    callMoneyTool($this, 'record_debt_payment', ['debtId' => $debt->id, 'amountCentavos' => 40_000, 'accountId' => $account->id])->assertOk();
    expect($account->fresh()->balance)->toBe(60_000);

    callMoneyTool($this, 'delete_debt', ['debtId' => $debt->id])->assertOk()->assertJsonPath('result.structuredContent.debt.id', $debt->id);

    expect(Debt::find($debt->id))->toBeNull()->and($account->fresh()->balance)->toBe(100_000);
});

test('a read-only token cannot edit or delete a debt', function (string $tool): void {
    $user = signedIn(['mcp:use']);
    $debt = Debt::factory()->for($user)->create(['name' => 'Mine']);

    callMoneyTool($this, $tool, ['debtId' => $debt->id, 'name' => 'Changed'])->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($debt->fresh()?->name)->toBe('Mine');
})->with(['update_debt', 'delete_debt']);

test('a bill is created paid from an account', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create();

    callMoneyTool($this, 'create_bill', ['name' => 'Meralco', 'amountCentavos' => 350_050, 'frequency' => 'monthly', 'dueDay' => 20, 'accountId' => $account->id])
        ->assertOk()->assertJsonPath('result.structuredContent.bill.amount', 350_050);

    $bill = $user->bills()->firstOrFail();
    expect($bill->account_id)->toBe($account->id)->and($bill->autopay)->toBeFalse()->and($bill->due_month)->toBeNull();
});

test('a bill that breaks the rules is rejected and nothing is written', function (array $arguments): void {
    $user = signedIn();

    callMoneyTool($this, 'create_bill', $arguments)->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($user->bills()->count())->toBe(0);
})->with([
    'annual without a due month' => [['name' => 'X', 'amountCentavos' => 100, 'frequency' => 'annual', 'dueDay' => 1]],
    'zero amount' => [['name' => 'X', 'amountCentavos' => 0, 'frequency' => 'monthly', 'dueDay' => 1]],
    'another user\'s account' => [['name' => 'X', 'amountCentavos' => 100, 'frequency' => 'monthly', 'dueDay' => 1, 'accountId' => 999_999]],
]);

test('a bill edit changes only what it names, and a card replaces the account', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create();
    $card = Debt::factory()->for($user)->create(['type' => DebtType::CreditCard]);
    $bill = Bill::factory()->for($user)->create(['name' => 'Netflix', 'amount' => 54_900, 'frequency' => 'monthly', 'due_day' => 5, 'account_id' => $account->id]);

    callMoneyTool($this, 'update_bill', ['billId' => $bill->id, 'amountCentavos' => 64_900, 'cardId' => $card->id])
        ->assertOk()->assertJsonPath('result.structuredContent.bill.cardId', $card->id);

    $bill->refresh();
    expect($bill->amount)->toBe(64_900)
        ->and($bill->name)->toBe('Netflix')
        ->and($bill->due_day)->toBe(5)
        ->and($bill->account_id)->toBeNull()
        ->and($bill->debt_id)->toBe($card->id);
});

test('deleting a bill keeps the transactions that paid it', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 100_000]);
    $bill = Bill::factory()->for($user)->create(['account_id' => $account->id]);

    callMoneyTool($this, 'record_transaction', ['amountCentavos' => 20_000, 'category' => 'home', 'billId' => $bill->id])->assertOk();
    callMoneyTool($this, 'delete_bill', ['billId' => $bill->id])->assertOk()->assertJsonPath('result.structuredContent.bill.id', $bill->id);

    expect(Bill::find($bill->id))->toBeNull()
        ->and($user->transactions()->count())->toBe(1)
        ->and($user->transactions()->first()->bill_id)->toBeNull()
        ->and($account->fresh()->balance)->toBe(80_000);
});

test('another user\'s bill cannot be edited or deleted', function (string $tool): void {
    signedIn();
    $bill = Bill::factory()->create(['name' => 'Theirs']);

    callMoneyTool($this, $tool, ['billId' => $bill->id, 'name' => 'Mine'])->assertOk()->assertJsonPath('result.isError', true);

    expect($bill->fresh()?->name)->toBe('Theirs');
})->with(['update_bill', 'delete_bill']);

test('a read-only token cannot add, edit or delete a bill', function (string $tool): void {
    $user = signedIn(['mcp:use']);
    $bill = Bill::factory()->for($user)->create(['name' => 'Mine']);

    callMoneyTool($this, $tool, ['billId' => $bill->id, 'name' => 'Changed', 'amountCentavos' => 100, 'frequency' => 'monthly', 'dueDay' => 1])
        ->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($bill->fresh()?->name)->toBe('Mine')->and($user->bills()->count())->toBe(1);
})->with(['create_bill', 'update_bill', 'delete_bill']);

function cardWithBalance(User $user, int $revolving): Debt
{
    $card = Debt::factory()->for($user)->create(['type' => DebtType::CreditCard, 'interest_type' => 'revolving', 'monthly_interest_rate' => 3.5, 'due_day' => 28]);
    CardDetail::factory()->for($card)->create(['revolving_balance' => $revolving]);

    return $card;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function conversionArguments(Debt $card, array $overrides = []): array
{
    return [
        'debtId' => $card->id, 'description' => 'Balance conversion', 'principalCentavos' => 3_095_790,
        'monthlyAmountCentavos' => 279_034, 'totalMonths' => 12, 'startMonth' => now()->format('Y-m'),
        'convertFromRevolving' => true, 'feeCentavos' => 50_000,
        ...$overrides,
    ];
}

test('converting a card\'s balance moves it into a plan and charges only the fee', function (): void {
    $user = signedIn();
    $card = cardWithBalance($user, 3_095_790);

    callMoneyTool($this, 'add_debt_plan', conversionArguments($card))
        ->assertOk()
        ->assertJsonPath('result.structuredContent.plan.remainingBalance', 3_348_408)
        ->assertJsonPath('result.structuredContent.plan.monthsLeft', 12)
        ->assertJsonPath('result.structuredContent.revolvingBalanceAfter', 0)
        ->assertJsonPath('result.structuredContent.feeTransaction.amount', 50_000);

    $plan = $card->paymentPlans()->sole();
    $fee = $user->transactions()->sole();
    expect($plan->principal)->toBe(3_095_790)
        ->and($plan->interest_type->value)->toBe('add_on')
        ->and($plan->in_minimum)->toBeFalse()
        ->and($card->cardDetail->revolving_balance)->toBe(0)
        ->and($card->balanceSnapshots()->sole()->revolving_balance)->toBe(0)
        ->and($fee->amount)->toBe(50_000)
        ->and($fee->debt_id)->toBe($card->id)
        ->and($fee->account_id)->toBeNull();
});

test('converting more than the revolving balance is rejected, showing both amounts, and changes nothing', function (): void {
    $user = signedIn();
    $card = cardWithBalance($user, 2_664_602);

    callMoneyTool($this, 'add_debt_plan', conversionArguments($card))
        ->assertOk()->assertJsonPath('result.isError', true)->assertSee(['3095790', '2664602']);

    expect($card->cardDetail->revolving_balance)->toBe(2_664_602)
        ->and($card->paymentPlans()->count())->toBe(0)
        ->and($user->transactions()->count())->toBe(0);
});

test('a plan for a new purchase leaves the revolving balance alone', function (): void {
    $user = signedIn();
    $card = cardWithBalance($user, 1_000_000);

    callMoneyTool($this, 'add_debt_plan', ['debtId' => $card->id, 'description' => 'Laptop', 'monthlyAmountCentavos' => 100_000, 'totalMonths' => 6, 'startMonth' => '2027-01', 'inMinimum' => true])
        ->assertOk()->assertJsonPath('result.structuredContent.revolvingBalanceAfter', 1_000_000);

    expect($card->paymentPlans()->sole())->principal->toBe(600_000)->in_minimum->toBeTrue()->interest_type->toBeNull()
        ->and($user->transactions()->count())->toBe(0);
});

test('a loan can take a second plan, but not a conversion or a fee', function (): void {
    $user = signedIn();
    $loan = Debt::factory()->for($user)->create();
    PaymentPlan::factory()->for($loan)->create();
    $arguments = ['debtId' => $loan->id, 'description' => 'Top up', 'principalCentavos' => 300_000, 'monthlyAmountCentavos' => 100_000, 'totalMonths' => 3, 'startMonth' => '2027-01'];

    callMoneyTool($this, 'add_debt_plan', [...$arguments, 'convertFromRevolving' => true])->assertJsonPath('result.isError', true);
    callMoneyTool($this, 'add_debt_plan', [...$arguments, 'feeCentavos' => 100])->assertJsonPath('result.isError', true);
    expect($loan->paymentPlans()->count())->toBe(1);

    callMoneyTool($this, 'add_debt_plan', $arguments)->assertOk()->assertJsonPath('result.structuredContent.debtId', $loan->id);
    expect($loan->paymentPlans()->count())->toBe(2);
});

test('an informal debt cannot take a plan', function (): void {
    $user = signedIn();
    $debt = Debt::factory()->for($user)->create(['type' => DebtType::Informal, 'outstanding_balance' => 100_000]);

    callMoneyTool($this, 'add_debt_plan', ['debtId' => $debt->id, 'description' => 'X', 'monthlyAmountCentavos' => 100, 'totalMonths' => 3, 'startMonth' => '2027-01'])
        ->assertOk()->assertJsonPath('result.isError', true);

    expect($debt->paymentPlans()->count())->toBe(0);
});

test('a plan that breaks the rules is rejected and nothing is written', function (array $overrides): void {
    $user = signedIn();
    $card = cardWithBalance($user, 3_095_790);

    callMoneyTool($this, 'add_debt_plan', conversionArguments($card, $overrides))->assertOk()->assertJsonPath('result.isError', true);

    expect($card->paymentPlans()->count())->toBe(0)
        ->and($card->cardDetail->revolving_balance)->toBe(3_095_790)
        ->and($user->transactions()->count())->toBe(0);
})->with([
    'a conversion without a principal' => [['principalCentavos' => null]],
    'no description' => [['description' => null]],
    'zero a month' => [['monthlyAmountCentavos' => 0]],
    'too many months' => [['totalMonths' => 361]],
    'a bad start month' => [['startMonth' => '2027-13']],
    'more borrowed than repaid' => [['monthlyAmountCentavos' => 100_000]],
    'a zero fee' => [['feeCentavos' => 0]],
]);

test('a plan edit changes only what it names and recalculates what is left', function (): void {
    $this->travelTo('2026-12-15');
    $user = signedIn();
    $card = cardWithBalance($user, 500_000);
    $plan = PaymentPlan::factory()->for($card)->create(['description' => 'Laptop', 'monthly_amount' => 100_000, 'total_months' => 12, 'principal' => 1_200_000, 'start_month' => '2026-11-01', 'in_minimum' => true]);
    $payment = DebtPayment::factory()->for($card)->create(['payment_plan_id' => $plan->id]);

    callMoneyTool($this, 'update_debt_plan', ['planId' => $plan->id, 'totalMonths' => 6])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.plan.monthsLeft', 5)
        ->assertJsonPath('result.structuredContent.plan.remainingBalance', 500_000);

    expect($plan->fresh())->description->toBe('Laptop')->monthly_amount->toBe(100_000)->principal->toBe(600_000)->in_minimum->toBeTrue()
        ->and($payment->fresh()->payment_plan_id)->toBe($plan->id)
        ->and($card->cardDetail->revolving_balance)->toBe(500_000);
});

test('a plan can be marked paid off without touching its terms', function (): void {
    $user = signedIn();
    $plan = PaymentPlan::factory()->for(cardWithBalance($user, 0))->create(['interest_type' => 'add_on', 'principal' => 1_000_000]);

    callMoneyTool($this, 'update_debt_plan', ['planId' => $plan->id, 'status' => 'paid_off'])
        ->assertOk()->assertJsonPath('result.structuredContent.plan.remainingBalance', 0);

    expect($plan->fresh())->status->value->toBe('paid_off')->principal->toBe(1_000_000)->interest_type->value->toBe('add_on');
});

test('a bad plan edit is rejected and nothing changes', function (array $changes): void {
    $user = signedIn();
    $plan = PaymentPlan::factory()->for(cardWithBalance($user, 0))->create();

    callMoneyTool($this, 'update_debt_plan', ['planId' => $plan->id, ...$changes])->assertOk()->assertJsonPath('result.isError', true);

    expect($plan->fresh())->monthly_amount->toBe(100_000)->principal->toBe(1_200_000)->total_months->toBe(12)->status->value->toBe('active');
})->with([
    'unknown status' => [['status' => 'cancelled']],
    'zero a month' => [['monthlyAmountCentavos' => 0]],
    'no months' => [['totalMonths' => 0]],
    'more borrowed than repaid' => [['principalCentavos' => 1_200_001]],
]);

test('deleting a plan can put its principal back on the card', function (): void {
    $user = signedIn();
    $card = cardWithBalance($user, 100_000);
    [$first, $second] = PaymentPlan::factory()->count(2)->for($card)->create();

    callMoneyTool($this, 'delete_debt_plan', ['planId' => $first->id])
        ->assertOk()->assertJsonPath('result.structuredContent.revolvingBalanceAfter', 100_000);
    callMoneyTool($this, 'delete_debt_plan', ['planId' => $second->id, 'restoreToRevolvingCentavos' => 1_200_000])
        ->assertOk()->assertJsonPath('result.structuredContent.revolvingBalanceAfter', 1_300_000);

    expect($card->paymentPlans()->count())->toBe(0)->and($card->cardDetail->revolving_balance)->toBe(1_300_000);
});

test('a plan with recorded payments cannot be deleted', function (): void {
    $user = signedIn();
    $card = cardWithBalance($user, 100_000);
    $plan = PaymentPlan::factory()->for($card)->create();
    DebtPayment::factory()->for($card)->create(['payment_plan_id' => $plan->id]);

    callMoneyTool($this, 'delete_debt_plan', ['planId' => $plan->id, 'restoreToRevolvingCentavos' => 100])
        ->assertOk()->assertJsonPath('result.isError', true)->assertSee('update_debt_plan');

    expect($plan->fresh())->not->toBeNull()->and($card->cardDetail->revolving_balance)->toBe(100_000);
});

test('payments not linked to a plan do not block its deletion, but are reported', function (): void {
    $user = signedIn();
    $loan = Debt::factory()->for($user)->create();
    $plan = PaymentPlan::factory()->for($loan)->create();
    DebtPayment::factory()->for($loan)->create();

    callMoneyTool($this, 'delete_debt_plan', ['planId' => $plan->id])->assertOk()->assertJsonPath('result.structuredContent.unlinkedPayments', 1);

    expect($plan->fresh())->toBeNull()->and($loan->payments()->count())->toBe(1);
});

test('a bad restore amount is rejected and the plan stays', function (): void {
    $user = signedIn();
    $loanPlan = PaymentPlan::factory()->for(Debt::factory()->for($user))->create();
    $cardPlan = PaymentPlan::factory()->for(cardWithBalance($user, 0))->create();

    callMoneyTool($this, 'delete_debt_plan', ['planId' => $loanPlan->id, 'restoreToRevolvingCentavos' => 100])->assertJsonPath('result.isError', true);
    callMoneyTool($this, 'delete_debt_plan', ['planId' => $cardPlan->id, 'restoreToRevolvingCentavos' => -1])->assertJsonPath('result.isError', true);

    expect(PaymentPlan::count())->toBe(2);
});

test('adjusting an account records the gap as one adjustment', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 273_589]);

    $response = callMoneyTool($this, 'adjust_account_balance', ['accountId' => $account->id, 'actualBalanceCentavos' => 539_489])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.oldBalance', 273_589)
        ->assertJsonPath('result.structuredContent.newBalance', 539_489)
        ->assertJsonPath('result.structuredContent.difference', 265_900);

    $adjustment = $user->transactions()->sole();
    $response->assertJsonPath('result.structuredContent.transactionId', $adjustment->id);
    expect($adjustment->kind->value)->toBe('adjustment_increase')
        ->and($adjustment->amount)->toBe(265_900)
        ->and($adjustment->note)->toBe('Reconciliation adjustment')
        ->and($adjustment->date->toDateString())->toBe(now()->toDateString())
        ->and($account->fresh()->balance)->toBe(539_489);
});

test('adjusting an account down keeps the note and date given', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 50_000]);

    callMoneyTool($this, 'adjust_account_balance', ['accountId' => $account->id, 'actualBalanceCentavos' => 0, 'note' => 'Lost cash', 'date' => '2026-12-01'])
        ->assertOk()->assertJsonPath('result.structuredContent.difference', -50_000);

    $adjustment = $user->transactions()->sole();
    expect($adjustment->kind->value)->toBe('adjustment_decrease')
        ->and($adjustment->note)->toBe('Lost cash')
        ->and($adjustment->date->toDateString())->toBe('2026-12-01')
        ->and($account->fresh()->balance)->toBe(0);
});

test('adjusting an account that already matches records nothing and says so', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 50_000]);

    callMoneyTool($this, 'adjust_account_balance', ['accountId' => $account->id, 'actualBalanceCentavos' => 50_000])
        ->assertOk()->assertSee('already matches')->assertJsonPath('result.structuredContent.transactionId', null);

    expect($user->transactions()->count())->toBe(0);
});

test('a bad adjustment is rejected and nothing changes', function (array $arguments): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 50_000]);

    callMoneyTool($this, 'adjust_account_balance', ['accountId' => $account->id, ...$arguments])->assertOk()->assertJsonPath('result.isError', true);

    expect($account->fresh()->balance)->toBe(50_000)->and($user->transactions()->count())->toBe(0);
})->with([
    'no balance' => [[]],
    'a negative balance' => [['actualBalanceCentavos' => -1]],
    'a bad date' => [['actualBalanceCentavos' => 1, 'date' => 'yesterday']],
]);

test('deleting an expense, income or adjustment puts the balance back', function (string $tool, array $arguments): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 100_000]);

    callMoneyTool($this, $tool, ['accountId' => $account->id, ...$arguments])->assertOk();
    $transaction = $user->transactions()->sole();
    expect($account->fresh()->balance)->not->toBe(100_000);

    callMoneyTool($this, 'delete_transaction', ['transactionId' => $transaction->id])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.transaction.id', $transaction->id)
        ->assertJsonPath('result.structuredContent.transaction.amount', $transaction->amount)
        ->assertJsonPath('result.structuredContent.accounts.0.balance', 100_000);

    expect($account->fresh()->balance)->toBe(100_000)->and($user->transactions()->count())->toBe(0);
})->with([
    'expense' => ['record_transaction', ['amountCentavos' => 25_000, 'category' => 'food']],
    'income' => ['record_transaction', ['kind' => 'income', 'amountCentavos' => 25_000]],
    'adjustment up' => ['adjust_account_balance', ['actualBalanceCentavos' => 130_000]],
    'adjustment down' => ['adjust_account_balance', ['actualBalanceCentavos' => 70_000]],
]);

test('deleting a transfer puts both sides back', function (): void {
    $user = signedIn();
    $from = Account::factory()->for($user)->create(['balance' => 100_000]);
    $to = Account::factory()->for($user)->create(['balance' => 5_000]);

    callMoneyTool($this, 'record_transaction', ['kind' => 'transfer', 'amountCentavos' => 40_000, 'accountId' => $from->id, 'toAccountId' => $to->id])->assertOk();
    callMoneyTool($this, 'delete_transaction', ['transactionId' => $user->transactions()->sole()->id])
        ->assertOk()->assertJsonCount(2, 'result.structuredContent.accounts');

    expect($from->fresh()->balance)->toBe(100_000)->and($to->fresh()->balance)->toBe(5_000);
});

test('deleting a card charge takes it off the card', function (): void {
    $user = signedIn();
    $card = cardWithBalance($user, 200_000);
    $projected = fn (): int => callMoneyTool($this, 'list_debts', [])->json('result.structuredContent.debts.0.card.projectedStatement');

    callMoneyTool($this, 'record_transaction', ['amountCentavos' => 30_000, 'category' => 'shopping', 'debtId' => $card->id])->assertOk();
    expect($projected())->toBe(230_000);

    callMoneyTool($this, 'delete_transaction', ['transactionId' => $user->transactions()->sole()->id])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.card.projectedStatement', 200_000)
        ->assertJsonPath('result.structuredContent.card.revolvingBalance', 200_000);

    expect($projected())->toBe(200_000);
});

test('deleting a bill payment makes the bill unpaid again', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 100_000]);
    $bill = Bill::factory()->for($user)->create(['account_id' => $account->id]);
    $paid = fn (): bool => callMoneyTool($this, 'list_bills', [])->json('result.structuredContent.bills.0.paidThisMonth');

    callMoneyTool($this, 'record_transaction', ['amountCentavos' => 20_000, 'category' => 'home', 'billId' => $bill->id])->assertOk();
    expect($paid())->toBeTrue();

    callMoneyTool($this, 'delete_transaction', ['transactionId' => $user->transactions()->sole()->id])->assertOk();

    expect($paid())->toBeFalse()->and($account->fresh()->balance)->toBe(100_000);
});

test('deleting income reopens the pay day it settled', function (): void {
    $user = signedIn();
    $account = Account::factory()->for($user)->create(['balance' => 0]);
    $source = IncomeSource::factory()->for($user)->create();

    callMoneyTool($this, 'record_transaction', ['kind' => 'income', 'amountCentavos' => 500_000, 'accountId' => $account->id, 'incomeSourceId' => $source->id, 'payDate' => now()->toDateString()])->assertOk();
    expect($source->receipts()->count())->toBe(1);

    callMoneyTool($this, 'delete_transaction', ['transactionId' => $user->transactions()->sole()->id])->assertOk();

    expect($source->receipts()->count())->toBe(0)->and($account->fresh()->balance)->toBe(0);
});

test('deleting a charge that is also on an imported statement says the imported one counts', function (): void {
    $user = signedIn();
    $card = cardWithBalance($user, 0);
    $manual = Transaction::factory()->for($user)->onCard($card)->create();
    $imported = Transaction::factory()->for($user)->onCard($card)->create(['source' => 'statement_import', 'matched_transaction_id' => $manual->id]);

    callMoneyTool($this, 'delete_transaction', ['transactionId' => $imported->id])->assertOk()->assertJsonPath('result.isError', true);
    callMoneyTool($this, 'delete_transaction', ['transactionId' => $manual->id])->assertOk()->assertSee('imported entry now counts');

    expect($user->transactions()->counted()->sole()->id)->toBe($imported->id);
});

test('a delete without a usable id is rejected', function (array $arguments): void {
    $user = signedIn();
    Transaction::factory()->for($user)->create(['account_id' => Account::factory()->for($user)]);

    callMoneyTool($this, 'delete_transaction', $arguments)->assertOk()->assertJsonPath('result.isError', true);

    expect($user->transactions()->count())->toBe(1);
})->with(['no id' => [[]], 'not a number' => [['transactionId' => 'all']], 'unknown id' => [['transactionId' => 999_999]]]);

/**
 * A call to each plan, balance and delete tool that would succeed for $owner.
 *
 * @return array{0: array<string, mixed>, 1: Closure(): array<int, mixed>}
 */
function ownedCall(User $owner, string $tool): array
{
    $card = cardWithBalance($owner, 3_095_790);
    $plan = PaymentPlan::factory()->for($card)->create();
    $account = Account::factory()->for($owner)->create(['balance' => 50_000]);
    $transaction = Transaction::factory()->for($owner)->create(['account_id' => $account->id]);

    return [
        match ($tool) {
            'add_debt_plan' => conversionArguments($card),
            'update_debt_plan' => ['planId' => $plan->id, 'description' => 'Changed'],
            'delete_debt_plan' => ['planId' => $plan->id, 'restoreToRevolvingCentavos' => 100],
            'adjust_account_balance' => ['accountId' => $account->id, 'actualBalanceCentavos' => 1],
            default => ['transactionId' => $transaction->id],
        },
        fn (): array => [
            $card->cardDetail()->sole()->revolving_balance,
            $card->paymentPlans()->pluck('description')->all(),
            $account->fresh()->balance,
            $owner->transactions()->pluck('id')->all(),
        ],
    ];
}

dataset('plan, balance and delete tools', [
    'add_debt_plan' => ['add_debt_plan', 'No debt'],
    'update_debt_plan' => ['update_debt_plan', 'No plan'],
    'delete_debt_plan' => ['delete_debt_plan', 'No plan'],
    'adjust_account_balance' => ['adjust_account_balance', 'No account'],
    'delete_transaction' => ['delete_transaction', 'No entry'],
]);

test('another user\'s id is not found and nothing changes', function (string $tool, string $error): void {
    signedIn();
    [$arguments, $state] = ownedCall(User::factory()->create(), $tool);
    $before = $state();

    callMoneyTool($this, $tool, $arguments)->assertOk()->assertJsonPath('result.isError', true)->assertSee($error);

    expect($state())->toBe($before);
})->with('plan, balance and delete tools');

test('a read-only token cannot change plans, balances or entries', function (string $tool): void {
    [$arguments, $state] = ownedCall(signedIn(['mcp:use']), $tool);
    $before = $state();

    callMoneyTool($this, $tool, $arguments)->assertOk()->assertJsonMissingPath('result.structuredContent');

    expect($state())->toBe($before);
})->with('plan, balance and delete tools');

test('recording a card payment lowers its revolving balance unless it pays an installment', function (): void {
    $user = signedIn();
    $card = Debt::factory()->for($user)->create(['type' => DebtType::CreditCard]);
    CardDetail::factory()->for($card)->create(['revolving_balance' => 90_000]);
    $plan = PaymentPlan::factory()->for($card)->create();
    $otherPlan = PaymentPlan::factory()->create();
    $pay = fn (array $arguments): TestResponse => $this->postJson('/mcp/money', rpc('tools/call', [
        'name' => 'record_debt_payment',
        'arguments' => ['debtId' => $card->id, 'amountCentavos' => 40_000, ...$arguments],
    ]))->assertOk();

    $pay([])->assertJsonPath('result.structuredContent.revolvingBalanceAfter', 50_000);
    $pay(['planId' => $plan->id])->assertJsonPath('result.structuredContent.revolvingBalanceAfter', 50_000);
    $pay(['planId' => $otherPlan->id])->assertJsonMissingPath('result.structuredContent');

    expect($card->payments()->pluck('payment_plan_id')->all())->toBe([null, $plan->id]);
});
