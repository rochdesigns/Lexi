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
class UpdateBill extends WriteTool
{
    protected string $name = 'update_bill';

    protected string $description = 'Change one existing bill, by its id from list_bills. Pass only the fields to change; the rest stay as they are. Pass null to clear accountId or cardId. Setting accountId clears cardId and the other way round. Same rules as create_bill. Past payments are not changed.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'billId' => $schema->integer()->required()->description('The bill to change, from list_bills.'),
            'name' => $schema->string()->max(100),
            'amountCentavos' => $schema->integer()->min(1)->description('New amount in centavos.'),
            'frequency' => $schema->string()->enum(['monthly', 'quarterly', 'annual']),
            'dueDay' => $schema->integer()->min(1)->max(31),
            'dueMonth' => $schema->integer()->min(1)->max(12)->description('Quarterly and annual only.'),
            'autopay' => $schema->boolean(),
            'accountId' => $schema->integer()->description('The account it is paid from, or null.'),
            'cardId' => $schema->integer()->description('The credit card it is charged to, or null.'),
        ];
    }

    public function handle(Request $request): ResponseFactory|Response
    {
        if (($refusal = $this->refuseWithoutWriteScope($request)) !== null) {
            return $refusal;
        }

        $user = $this->userFor($request);
        $billId = $request->get('billId');
        $bill = is_int($billId) ? $user->bills()->find($billId) : null;

        if ($bill === null) {
            return Response::error('No bill with that billId. Get ids from list_bills.');
        }

        $changes = CreateBill::formInput($request->all());

        if (($changes['debt_id'] ?? null) !== null && ! array_key_exists('account_id', $changes)) {
            $changes['account_id'] = null;
        }

        if (($changes['account_id'] ?? null) !== null && ! array_key_exists('debt_id', $changes)) {
            $changes['debt_id'] = null;
        }

        $form = CreateBill::validatedForm($user, [
            'name' => $bill->name,
            'amount' => $bill->amount / 100,
            'frequency' => $bill->frequency->value,
            'due_day' => $bill->due_day,
            'due_month' => $bill->due_month,
            'autopay' => $bill->autopay,
            'account_id' => $bill->account_id,
            'debt_id' => $bill->debt_id,
            ...$changes,
        ]);

        $bill->update($form->billAttributes());

        return $this->respond('Updated bill "'.$bill->name.'".', ['bill' => CreateBill::billRow($bill->refresh())]);
    }
}
