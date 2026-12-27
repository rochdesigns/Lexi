<?php

namespace App\Mcp\Tools\Money\Write;

use App\Http\Requests\Money\DebtRequest;
use App\Mcp\Tools\Money\WriteTool;
use App\Services\Money\Ledger;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Routing\Route;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class UpdateDebt extends WriteTool
{
    protected string $name = 'update_debt';

    protected string $description = 'Change one existing debt\'s details, by its id from list_debts. Pass only the fields to change; the rest stay as they are, and pass null to clear an optional field such as lender or notes. Validated with the same rules as create_debt for the debt\'s (new) type. Payment plans, installments and payments are not changed here: use add_debt_plan, update_debt_plan or delete_debt_plan for plans and record_debt_payment for payments. To turn a card\'s revolving balance into an installment use add_debt_plan with convertFromRevolving, not revolvingBalanceCentavos. Set status to paid_off to mark a debt cleared.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'debtId' => $schema->integer()->required()->description('The debt to change, from list_debts.'),
            'name' => $schema->string()->max(100),
            'type' => $schema->string()->enum(['credit_card', 'loan', 'bnpl', 'informal'])->description('Changing away from credit_card drops its card details.'),
            'interestType' => $schema->string()->enum(['none', 'amortized', 'add_on', 'revolving']),
            'status' => $schema->string()->enum(['active', 'paid_off']),
            'lender' => $schema->string()->max(100),
            'monthlyInterestRate' => $schema->number()->min(0)->max(100)->description('Interest per month as a percent.'),
            'dueDay' => $schema->integer()->min(1)->max(31),
            'dueDaysAfterStatement' => $schema->integer()->min(1)->max(60)->description('Credit card only: due this many days after the statement closes, instead of a fixed dueDay.'),
            'notes' => $schema->string()->max(2000),
            'outstandingBalanceCentavos' => $schema->integer()->min(0)->description('Informal debts only: what is still owed, in centavos (100 centavos = 1 PHP).'),
            'targetPayoffDate' => $schema->string()->format('date')->description('Informal debts only: YYYY-MM-DD.'),
            'creditLimitCentavos' => $schema->integer()->min(0)->description('Credit card only.'),
            'statementDay' => $schema->integer()->min(1)->max(31)->description('Credit card only.'),
            'minPaymentPercent' => $schema->number()->min(0)->max(100)->description('Credit card only.'),
            'minPaymentFloorCentavos' => $schema->integer()->min(0)->description('Credit card only.'),
            'chargesDueInFullCentavos' => $schema->integer()->min(0)->description('Credit card only.'),
            'revolvingBalanceCentavos' => $schema->integer()->min(0)->description('Credit card only: the balance carried over and charged interest.'),
        ];
    }

    public function handle(Request $request, Ledger $ledger): ResponseFactory|Response
    {
        if (($refusal = $this->refuseWithoutWriteScope($request)) !== null) {
            return $refusal;
        }

        $user = $this->userFor($request);
        $debtId = $request->get('debtId');
        $debt = is_int($debtId) ? $user->debts()->with('cardDetail')->find($debtId) : null;

        if ($debt === null) {
            return Response::error('No debt with that debtId. Get ids from list_debts.');
        }

        $form = DebtRequest::create('/', 'PUT', [...$this->currentInput($debt), ...$this->changes($request->all())]);
        $route = (new Route('PUT', '/', []))->bind($form);
        $route->setParameter('debt', $debt);
        $form->setContainer(app())->setRedirector(app('redirect'))->setUserResolver(fn () => $user)->setRouteResolver(fn () => $route);
        $form->validateResolved();

        $ledger->updateDebt($debt, $form);
        $debt->refresh();

        return $this->respond('Updated debt "'.$debt->name.'".', [
            'debt' => [
                'id' => $debt->id,
                'name' => $debt->name,
                'type' => $debt->type->value,
                'interestType' => $debt->interest_type->value,
                'status' => $debt->status->value,
            ],
        ]);
    }

    /**
     * The arguments given, in the form's field names and pesos. A null clears the field.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function changes(array $arguments): array
    {
        $input = [];

        foreach ([...CreateDebt::FIELDS, 'status' => 'status'] as $argument => $field) {
            if (array_key_exists($argument, $arguments)) {
                $input[$field] = $arguments[$argument];
            }
        }

        foreach (CreateDebt::AMOUNT_FIELDS as $argument => $field) {
            if (array_key_exists($argument, $arguments) && $field !== 'total_due') {
                $input[$field] = $arguments[$argument] === null ? null : (int) $arguments[$argument] / 100;
            }
        }

        return $input;
    }

    /**
     * The debt as it stands, in the form's field names and pesos, so a partial
     * edit validates as the whole debt.
     *
     * @return array<string, mixed>
     */
    private function currentInput(mixed $debt): array
    {
        $card = $debt->cardDetail;
        $pesos = fn (?int $centavos): ?float => $centavos === null ? null : $centavos / 100;

        return [
            'name' => $debt->name,
            'type' => $debt->type->value,
            'lender' => $debt->lender,
            'interest_type' => $debt->interest_type->value,
            'monthly_interest_rate' => $debt->monthly_interest_rate,
            'due_day' => $debt->due_day,
            'status' => $debt->status->value,
            'notes' => $debt->notes,
            'outstanding_balance' => $pesos($debt->outstanding_balance),
            'target_payoff_date' => $debt->target_payoff_date?->toDateString(),
            'credit_limit' => $pesos($card?->credit_limit),
            'statement_day' => $card?->statement_day,
            'due_days_after_statement' => $card?->due_days_after_statement,
            'min_payment_percent' => $card?->min_payment_percent,
            'min_payment_floor' => $pesos($card?->min_payment_floor),
            'charges_due_in_full' => $pesos($card?->charges_due_in_full),
            'revolving_balance' => $pesos($card?->revolving_balance),
        ];
    }
}
