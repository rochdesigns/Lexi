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

#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class DeleteDebt extends WriteTool
{
    protected string $name = 'delete_debt';

    protected string $description = 'Permanently delete one debt, by its id from list_debts, with its payment plans and payment history. Money its payments took from an account is put back into that account. To remove only one of its plans use delete_debt_plan. This cannot be undone: confirm with the user first, and to record that a debt was cleared use update_debt with status paid_off instead.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'debtId' => $schema->integer()->required()->description('The debt to delete, from list_debts.'),
        ];
    }

    public function handle(Request $request, Ledger $ledger): ResponseFactory|Response
    {
        if (($refusal = $this->refuseWithoutWriteScope($request)) !== null) {
            return $refusal;
        }

        $debtId = $request->get('debtId');
        $debt = is_int($debtId) ? $this->userFor($request)->debts()->find($debtId) : null;

        if ($debt === null) {
            return Response::error('No debt with that debtId. Get ids from list_debts.');
        }

        $ledger->removeDebt($debt);

        return $this->respond('Deleted debt "'.$debt->name.'".', [
            'debt' => ['id' => $debt->id, 'name' => $debt->name],
        ]);
    }
}
