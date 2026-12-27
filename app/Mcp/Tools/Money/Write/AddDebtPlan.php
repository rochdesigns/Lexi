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

#[IsDestructive(false)]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class AddDebtPlan extends WriteTool
{
    use PlanRules;

    protected string $name = 'add_debt_plan';

    protected string $description = 'Add an installment plan to a debt that already exists: a new installment on a credit card, or another payment plan on a loan or bnpl. Not for informal debts. For a debt that is not in Lexi yet use create_debt, and to change a plan use update_debt_plan. When the bank converts a card\'s carried balance to installments, set convertFromRevolving so the principal leaves the revolving balance and is not counted twice; leave it out for a new purchase on installment. A conversion or processing fee goes in feeCentavos, so do not also record it with record_transaction. Get debtId from list_debts, check its plans first, and do not call it twice for the same plan.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'debtId' => $schema->integer()->required()->description('The debt the plan is on, from list_debts.'),
            'description' => $schema->string()->required()->max(150)->description('What the plan is for, such as "Laptop" or "Balance conversion".'),
            'monthlyAmountCentavos' => $schema->integer()->min(1)->required()->description('What it costs each month, interest included, in centavos (100 centavos = 1 PHP).'),
            'totalMonths' => $schema->integer()->required()->min(1)->max(360),
            'startMonth' => $schema->string()->required()->description('YYYY-MM of the first payment.'),
            'principalCentavos' => $schema->integer()->min(1)->description('The amount borrowed, if there is interest. Defaults to everything the plan repays. Required for convertFromRevolving, and for amortized and add_on debts.'),
            'inMinimum' => $schema->boolean()->description('Credit card only: true if the card counts it within its minimum payment. Defaults to false.'),
            'convertFromRevolving' => $schema->boolean()->description('Credit card only: takes principalCentavos out of the card\'s revolving balance. Rejected if the balance is smaller than that. Defaults to false.'),
            'feeCentavos' => $schema->integer()->min(1)->description('Credit card only: a one-time fee, recorded as an expense charged to the card today.'),
        ];
    }

    public function handle(Request $request, Ledger $ledger, Projection $projection): ResponseFactory|Response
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

        $data = $request->validate([
            'monthlyAmountCentavos' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'totalMonths' => ['required', 'integer', 'between:1,360'],
            'principalCentavos' => ['nullable', 'required_if_accepted:convertFromRevolving', 'integer', 'min:1', 'max:100000000000'],
            'inMinimum' => ['nullable', 'boolean'],
            'convertFromRevolving' => ['nullable', 'boolean'],
            'feeCentavos' => ['nullable', 'integer', 'min:1', 'max:100000000000'],
        ]);

        $convert = (bool) ($data['convertFromRevolving'] ?? false);
        $principal = $data['principalCentavos'] ?? null;
        $fee = $data['feeCentavos'] ?? 0;
        $card = $debt->cardDetail;

        if ($debt->type->value === 'informal') {
            return Response::error('An informal debt has no payment plans, only a balance. Use update_debt to change it.');
        }

        if ($card === null && ($convert || $fee > 0)) {
            return Response::error('convertFromRevolving and feeCentavos are for credit cards only.');
        }

        $form = $this->planForm($user, 'debt', $debt, [
            'description' => $request->get('description'),
            'principal' => $principal === null ? null : $principal / 100,
            'monthly_amount' => $data['monthlyAmountCentavos'] / 100,
            'total_months' => $data['totalMonths'],
            'start_month' => $request->get('startMonth'),
            'interest_type' => $card === null ? null : $this->installmentInterest($principal, $data['monthlyAmountCentavos'], $data['totalMonths']),
            'in_minimum' => $data['inMinimum'] ?? false,
        ]);

        $added = $ledger->addPlan($debt, $form->planAttributes($projection), $convert ? (int) $principal : 0, $fee);

        return $this->respond('Added plan "'.$added['plan']->description.'" to "'.$debt->name.'".', [
            'debtId' => $debt->id,
            'plan' => $this->planRow($added['plan']->refresh(), $projection, Carbon::today()),
            'revolvingBalanceAfter' => $card?->refresh()->revolving_balance,
            'feeTransaction' => $added['fee'] === null ? null : $this->transactionRow($added['fee']),
        ]);
    }
}
