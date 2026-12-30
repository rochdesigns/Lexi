<?php

namespace App\Services\Money;

use App\Http\Requests\Money\DebtRequest;
use App\Models\Money\Account;
use App\Models\Money\CardDetail;
use App\Models\Money\Debt;
use App\Models\Money\DebtPayment;
use App\Models\Money\DebtType;
use App\Models\Money\PaymentPlan;
use App\Models\Money\Transaction;
use App\Models\Money\TransactionCategory;
use App\Models\Money\TransactionKind;
use App\Models\Money\TransactionSource;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The writes behind recording money: one place, shared by the web controllers
 * and the MCP write tools, so both move balances the same way.
 */
class Ledger
{
    public function __construct(private Projection $projection) {}

    /**
     * Money received lands in the account straight away, and spending from an
     * account comes out of it.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function recordTransaction(User $user, array $attributes): Transaction
    {
        return DB::transaction(function () use ($user, $attributes): Transaction {
            $transaction = $user->transactions()->create($attributes);

            $this->move($transaction, 1);

            return $transaction;
        });
    }

    /**
     * Changes an entry, undoing what it did to its accounts before and applying
     * what it does after, so balances follow the edit.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function updateTransaction(Transaction $transaction, array $attributes): Transaction
    {
        return DB::transaction(function () use ($transaction, $attributes): Transaction {
            $this->move($transaction, -1);
            $transaction->update($attributes);
            $this->move($transaction, 1);

            return $transaction;
        });
    }

    /**
     * Deletes an entry, first undoing what it did to its accounts. The bill it
     * paid or pay day it settled is unpaid again, since both are read from entries.
     */
    public function removeTransaction(Transaction $transaction): void
    {
        DB::transaction(function () use ($transaction): void {
            $current = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);

            $this->move($current, -1);
            $current->delete();
        });
    }

    /**
     * Brings an account's balance to what the bank shows. The gap is recorded
     * as an adjustment, so the history says where the balance was corrected;
     * nothing is recorded when the two already match.
     */
    public function reconcileAccount(Account $account, int $actualBalance, ?string $date = null, ?string $note = null): ?Transaction
    {
        return DB::transaction(function () use ($account, $actualBalance, $date, $note): ?Transaction {
            $current = Account::query()->lockForUpdate()->findOrFail($account->id)->balance;
            $difference = $actualBalance - $current;

            if ($difference === 0) {
                return null;
            }

            return $this->recordTransaction($account->user, [
                'kind' => $difference > 0 ? TransactionKind::AdjustmentIncrease : TransactionKind::AdjustmentDecrease,
                'date' => $date ?? now()->toDateString(),
                'amount' => abs($difference),
                'category' => TransactionCategory::Adjustment,
                'note' => $note ?? 'Reconciliation adjustment',
                'source' => TransactionSource::Manual,
                'account_id' => $account->id,
            ]);
        });
    }

    /**
     * A new debt with what comes with it: a card's details and installments,
     * or a loan's or BNPL's first payment plan. The request has already
     * validated every type's own rules.
     */
    public function createDebt(User $user, DebtRequest $request): Debt
    {
        return DB::transaction(function () use ($user, $request): Debt {
            $debt = $user->debts()->create($request->debtAttributes());

            if ($request->isCard()) {
                $debt->cardDetail()->create($request->cardAttributes());

                foreach ($request->installmentAttributes() as $installment) {
                    $debt->paymentPlans()->create($installment);
                }
            }

            if ($request->wantsFirstPlan()) {
                $debt->paymentPlans()->create($request->planAttributes($this->projection));
            }

            return $debt;
        });
    }

    /**
     * Saves an edited debt. A debt that is no longer a card loses its card details.
     */
    public function updateDebt(Debt $debt, DebtRequest $request): void
    {
        DB::transaction(function () use ($debt, $request): void {
            $debt->update($request->debtAttributes());

            if ($request->isCard()) {
                $debt->cardDetail()->updateOrCreate([], $request->cardAttributes());
            } else {
                $debt->cardDetail()->delete();
            }
        });
    }

    /**
     * Adds a payment plan to a debt. On a card, $fromRevolving moves that much
     * out of the revolving balance into the plan, and $fee is charged to the
     * card as an expense.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{plan: PaymentPlan, fee: Transaction|null}
     */
    public function addPlan(Debt $debt, array $attributes, int $fromRevolving = 0, int $fee = 0): array
    {
        return DB::transaction(function () use ($debt, $attributes, $fromRevolving, $fee): array {
            if ($fromRevolving > 0) {
                $card = $debt->cardDetail()->lockForUpdate()->firstOrFail();

                if ($fromRevolving > $card->revolving_balance) {
                    throw ValidationException::withMessages([
                        'principal' => "The principal ({$fromRevolving} centavos) is more than the card's revolving balance ({$card->revolving_balance} centavos). Nothing was changed.",
                    ]);
                }

                $card->update(['revolving_balance' => $card->revolving_balance - $fromRevolving]);
            }

            $plan = $debt->paymentPlans()->create($attributes);

            return [
                'plan' => $plan,
                'fee' => $fee === 0 ? null : $this->recordTransaction($debt->user, [
                    'kind' => TransactionKind::Expense,
                    'date' => now()->toDateString(),
                    'amount' => $fee,
                    'category' => TransactionCategory::Other,
                    'note' => 'Installment fee: '.$plan->description,
                    'source' => TransactionSource::Manual,
                    'debt_id' => $debt->id,
                ]),
            ];
        });
    }

    /**
     * Deletes a payment plan. On a card, $toRevolving goes back to the revolving balance.
     */
    public function removePlan(PaymentPlan $plan, int $toRevolving = 0): void
    {
        DB::transaction(function () use ($plan, $toRevolving): void {
            if ($toRevolving > 0) {
                $card = $plan->debt->cardDetail()->lockForUpdate()->firstOrFail();
                $card->update(['revolving_balance' => $card->revolving_balance + $toRevolving]);
            }

            $plan->delete();
        });
    }

    /**
     * A debt with only a balance (informal) has it brought down, and so does a
     * card's revolving balance. For any other debt a payment is history. One
     * that names the account it was paid from takes the amount out of that account.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function recordDebtPayment(Debt $debt, array $attributes): DebtPayment
    {
        return DB::transaction(function () use ($debt, $attributes): DebtPayment {
            $payment = $debt->payments()->create($attributes);

            if ($payment->account_id !== null) {
                Account::whereKey($payment->account_id)->decrement('balance', $payment->amount);
            }

            if ($debt->type === DebtType::Informal && $debt->outstanding_balance !== null) {
                $debt->update(['outstanding_balance' => max(0, $debt->outstanding_balance - $payment->amount)]);
            }

            $this->payDownCard($debt, $payment);

            return $payment;
        });
    }

    /**
     * Takes a payment out of history, putting back what it did to the debt's
     * balance and to the account it was paid from.
     */
    public function removeDebtPayment(DebtPayment $payment): void
    {
        DB::transaction(function () use ($payment): void {
            $debt = $payment->debt;

            if ($debt->type === DebtType::Informal && $debt->outstanding_balance !== null) {
                $debt->update(['outstanding_balance' => $debt->outstanding_balance + $payment->amount]);
            }

            if ($payment->account_id !== null) {
                Account::whereKey($payment->account_id)->increment('balance', $payment->amount);
            }

            $card = $payment->balance_reduction > 0 ? $debt->cardDetail()->lockForUpdate()->first() : null;

            if ($card !== null && $this->isSinceLastStatement($card, $payment)) {
                $card->update(['revolving_balance' => $card->revolving_balance + $payment->balance_reduction]);
            }

            $payment->delete();
        });
    }

    /**
     * Takes a payment off the card's revolving balance, never below zero, and
     * notes how much came off. A payment towards an installment does not lower
     * it, and one from before the last statement closed is already in it.
     */
    private function payDownCard(Debt $debt, DebtPayment $payment): void
    {
        if ($debt->type !== DebtType::CreditCard || $payment->payment_plan_id !== null) {
            return;
        }

        $card = $debt->cardDetail()->lockForUpdate()->first();

        if ($card === null || ! $this->isSinceLastStatement($card, $payment)) {
            return;
        }

        $reduction = min($card->revolving_balance, $payment->amount);
        $card->update(['revolving_balance' => $card->revolving_balance - $reduction]);
        $payment->update(['balance_reduction' => $reduction]);
    }

    private function isSinceLastStatement(CardDetail $card, DebtPayment $payment): bool
    {
        $lastClosed = $this->projection->latestClosingDate($card->statement_day, now());

        return $payment->date->toDateString() > $lastClosed->toDateString();
    }

    /**
     * Deletes a debt with its history, first putting back into each account
     * what the debt's payments took from it.
     */
    public function removeDebt(Debt $debt): void
    {
        DB::transaction(function () use ($debt): void {
            foreach ($debt->payments()->whereNotNull('account_id')->get() as $payment) {
                Account::whereKey($payment->account_id)->increment('balance', $payment->amount);
            }

            $debt->delete();
        });
    }

    /**
     * Applies (1) or undoes (-1) what an entry did to its accounts: income adds
     * to the balance, an expense takes from it, and a transfer does both, one
     * on each side.
     */
    public function move(Transaction $transaction, int $direction): void
    {
        if ($transaction->kind === TransactionKind::Transfer) {
            if ($transaction->account_id !== null) {
                Account::whereKey($transaction->account_id)->decrement('balance', $direction * $transaction->amount);
            }

            if ($transaction->to_account_id !== null) {
                Account::whereKey($transaction->to_account_id)->increment('balance', $direction * $transaction->amount);
            }

            return;
        }

        if ($transaction->account_id === null) {
            return;
        }

        $adds = in_array($transaction->kind, [TransactionKind::Income, TransactionKind::AdjustmentIncrease], true);
        $change = $direction * ($adds ? 1 : -1) * $transaction->amount;

        Account::whereKey($transaction->account_id)->increment('balance', $change);
    }

    /**
     * The categories an expense can have.
     *
     * @return array<int, string>
     */
    public function expenseCategories(): array
    {
        return TransactionCategory::expenseValues();
    }
}
