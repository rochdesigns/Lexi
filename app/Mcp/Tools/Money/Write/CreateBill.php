<?php

namespace App\Mcp\Tools\Money\Write;

use App\Http\Requests\Money\BillRequest;
use App\Mcp\Tools\Money\WriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsDestructive(false)]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class CreateBill extends WriteTool
{
    /**
     * Where each argument goes in the bill form, which this tool validates
     * through so the rules cannot drift from the app's.
     */
    public const FIELDS = [
        'name' => 'name',
        'accountId' => 'account_id',
        'cardId' => 'debt_id',
        'frequency' => 'frequency',
        'dueDay' => 'due_day',
        'dueMonth' => 'due_month',
        'autopay' => 'autopay',
    ];

    protected string $name = 'create_bill';

    protected string $description = 'Add a new recurring bill: monthly, quarterly or annual. Check list_bills first and do not call it twice for the same bill; use update_bill or delete_bill for an existing one. Required: name, amountCentavos, frequency and dueDay; quarterly and annual bills also need dueMonth. A bill is paid from an account (accountId) or charged to a credit card (cardId), not both, or neither if the user has not said.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required()->max(100)->description('What the user calls the bill, such as "Meralco" or "Netflix".'),
            'amountCentavos' => $schema->integer()->required()->min(1)->description('The usual amount, in centavos (100 centavos = 1 PHP).'),
            'frequency' => $schema->string()->required()->enum(['monthly', 'quarterly', 'annual']),
            'dueDay' => $schema->integer()->required()->min(1)->max(31)->description('Day of the month it is due.'),
            'dueMonth' => $schema->integer()->min(1)->max(12)->description('Quarterly and annual only: the month it is due, 1-12. For quarterly, the first due month of the year; it repeats every third month.'),
            'autopay' => $schema->boolean()->description('True if it is paid automatically. Defaults to false.'),
            'accountId' => $schema->integer()->description('The account it is paid from, from list_accounts.'),
            'cardId' => $schema->integer()->description('The credit card it is charged to, from list_debts.'),
        ];
    }

    public function handle(Request $request): ResponseFactory|Response
    {
        if (($refusal = $this->refuseWithoutWriteScope($request)) !== null) {
            return $refusal;
        }

        $user = $this->userFor($request);
        $form = self::validatedForm($user, ['autopay' => false, ...self::formInput($request->all())]);
        $bill = $user->bills()->create($form->billAttributes());

        return $this->respond('Added bill "'.$bill->name.'".', ['bill' => self::billRow($bill)]);
    }

    /**
     * The arguments given, in the form's field names, with the amount in pesos. A null is kept so an edit can clear a field.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public static function formInput(array $arguments): array
    {
        $input = [];

        foreach (self::FIELDS as $argument => $field) {
            if (array_key_exists($argument, $arguments)) {
                $input[$field] = $arguments[$argument];
            }
        }

        if (array_key_exists('amountCentavos', $arguments)) {
            $input['amount'] = $arguments['amountCentavos'] === null ? null : (int) $arguments['amountCentavos'] / 100;
        }

        return $input;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function validatedForm(mixed $user, array $input): BillRequest
    {
        $form = BillRequest::create('/', 'POST', $input);
        $form->setContainer(app())->setRedirector(app('redirect'))->setUserResolver(fn () => $user);
        $form->validateResolved();

        return $form;
    }

    /**
     * @return array<string, mixed>
     */
    public static function billRow(mixed $bill): array
    {
        return [
            'id' => $bill->id,
            'name' => $bill->name,
            'amount' => $bill->amount,
            'frequency' => $bill->frequency->value,
            'dueDay' => $bill->due_day,
            'dueMonth' => $bill->due_month,
            'autopay' => $bill->autopay,
            'accountId' => $bill->account_id,
            'cardId' => $bill->debt_id,
        ];
    }
}
