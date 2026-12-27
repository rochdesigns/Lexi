<?php

namespace App\Mcp\Tools\Money\Write;

use App\Mcp\Tools\Money\WriteTool;
use App\Services\Money\Ledger;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class AdjustAccountBalance extends WriteTool
{
    protected string $name = 'adjust_account_balance';

    protected string $description = 'Match one account to the balance the user\'s bank or wallet really shows. Pass the real balance, not the difference: the gap is worked out here and recorded as a balance adjustment, which does not count as spending or income. Nothing is recorded when it already matches. Use it when the user reports an actual balance and the reason for the gap is not known; when it is a known expense, income or transfer use record_transaction instead. Accounts only: for a card\'s balance use update_debt. Get accountId from list_accounts.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'accountId' => $schema->integer()->required()->description('The account to match, from list_accounts.'),
            'actualBalanceCentavos' => $schema->integer()->min(0)->required()->description('The balance the bank shows now, in centavos: 100 centavos = 1 PHP, so PHP 5,394.89 is 539489.'),
            'note' => $schema->string()->max(200)->description('Defaults to "Reconciliation adjustment".'),
            'date' => $schema->string()->format('date')->description('YYYY-MM-DD to put on the adjustment. Defaults to today. The gap is always taken from the current balance.'),
        ];
    }

    public function handle(Request $request, Ledger $ledger): ResponseFactory|Response
    {
        if (($refusal = $this->refuseWithoutWriteScope($request)) !== null) {
            return $refusal;
        }

        $accountId = $request->get('accountId');
        $account = is_int($accountId) ? $this->userFor($request)->accounts()->find($accountId) : null;

        if ($account === null) {
            return Response::error('No account with that accountId. Get ids from list_accounts.');
        }

        $data = $request->validate([
            'actualBalanceCentavos' => ['required', 'integer', 'min:0', 'max:100000000000'],
            'note' => ['nullable', 'string', 'max:200'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $actual = $data['actualBalanceCentavos'];
        $transaction = $ledger->reconcileAccount($account, $actual, $data['date'] ?? null, $data['note'] ?? null);
        $difference = match ($transaction?->kind->value) {
            null => 0,
            'adjustment_increase' => $transaction->amount,
            default => -$transaction->amount,
        };

        return $this->respond($transaction === null ? 'The balance already matches. Nothing was recorded.' : 'Adjusted the balance of "'.$account->name.'".', [
            'accountId' => $account->id,
            'oldBalance' => $actual - $difference,
            'newBalance' => $actual,
            'difference' => $difference,
            'transactionId' => $transaction?->id,
        ]);
    }
}
