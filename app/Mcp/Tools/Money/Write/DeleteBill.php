<?php

namespace App\Mcp\Tools\Money\Write;

use App\Mcp\Tools\Money\WriteTool;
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
class DeleteBill extends WriteTool
{
    protected string $name = 'delete_bill';

    protected string $description = 'Permanently delete one recurring bill, by its id from list_bills. Transactions that paid it are kept but no longer linked to it, and account balances do not change. This cannot be undone: confirm with the user first.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'billId' => $schema->integer()->required()->description('The bill to delete, from list_bills.'),
        ];
    }

    public function handle(Request $request): ResponseFactory|Response
    {
        if (($refusal = $this->refuseWithoutWriteScope($request)) !== null) {
            return $refusal;
        }

        $billId = $request->get('billId');
        $bill = is_int($billId) ? $this->userFor($request)->bills()->find($billId) : null;

        if ($bill === null) {
            return Response::error('No bill with that billId. Get ids from list_bills.');
        }

        $bill->delete();

        return $this->respond('Deleted bill "'.$bill->name.'".', ['bill' => ['id' => $bill->id, 'name' => $bill->name]]);
    }
}
