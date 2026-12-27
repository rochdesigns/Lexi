<?php

namespace App\Mcp\Tools\Money\Write;

use App\Mcp\Tools\Money\WriteTool;
use App\Services\Money\Ledger;
use App\Services\Money\Projection;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class DeleteTransaction extends WriteTool
{
    protected string $name = 'delete_transaction';

    protected string $description = 'Permanently delete one expense, income, transfer or balance adjustment, by its id from list_transactions, and undo what it did: account balances go back (both sides of a transfer), a card charge comes off the card, a bill it paid is unpaid again and a pay day it settled is open again. Use it for a duplicate or an entry made by mistake; to correct one use update_transaction. It does not delete debt payments. This cannot be undone: confirm with the user first.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'transactionId' => $schema->integer()->required()->description('The entry to delete, from list_transactions.'),
        ];
    }

    public function handle(Request $request, Ledger $ledger, Projection $projection): ResponseFactory|Response
    {
        if (($refusal = $this->refuseWithoutWriteScope($request)) !== null) {
            return $refusal;
        }

        $user = $this->userFor($request);
        $transactionId = $request->get('transactionId');
        $transaction = is_int($transactionId) ? $user->transactions()->counted()->with('customCategory')->find($transactionId) : null;

        if ($transaction === null) {
            return Response::error('No entry with that transactionId. Get ids from list_transactions.');
        }

        $onStatement = $transaction->statementRow()->exists();

        $ledger->removeTransaction($transaction);

        $card = $transaction->debt_id === null
            ? null
            : $user->debts()->with(['cardDetail', 'paymentPlans.debt', 'transactions'])->find($transaction->debt_id);

        return $this->respond('Deleted '.str_replace('_', ' ', $transaction->kind->value).'.'.($onStatement ? ' The same charge was also imported from a card statement, and that imported entry now counts instead.' : ''), [
            'transaction' => $this->transactionRow($transaction),
            'accounts' => $user->accounts()
                ->whereIn('id', array_filter([$transaction->account_id, $transaction->to_account_id]))
                ->get()
                ->map(fn ($account): array => ['id' => $account->id, 'name' => $account->name, 'balance' => $account->balance])
                ->values()
                ->all(),
            'card' => $card?->cardDetail === null ? null : [
                'id' => $card->id,
                'name' => $card->name,
                'revolvingBalance' => $card->cardDetail->revolving_balance,
                'projectedStatement' => $projection->projectedNextStatement($card, Carbon::today()),
            ],
        ]);
    }
}
