<?php

namespace App\Mcp\Tools\Money\Write;

use App\Mcp\Tools\Money\WriteTool;
use App\Services\Money\Projection;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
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
class UpdateDebtPlan extends WriteTool
{
    use PlanRules;

    protected string $name = 'update_debt_plan';

    protected string $description = 'Change one existing payment plan or card installment, by its id from the plans in list_debts. Pass only the fields to change; the rest stay as they are. Recorded payments are kept, and the months left and remaining balance follow from the new terms. The card\'s revolving balance does not change: use update_debt for that. Set status to paid_off when a plan is cleared early or cancelled but has payments to keep. Use add_debt_plan for a new plan and delete_debt_plan for one entered by mistake.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'planId' => $schema->integer()->required()->description('The plan to change, from the plans in list_debts.'),
            'description' => $schema->string()->max(150),
            'principalCentavos' => $schema->integer()->min(1)->description('The amount borrowed, in centavos (100 centavos = 1 PHP). A plan without interest has it follow the monthly amount and months unless given.'),
            'monthlyAmountCentavos' => $schema->integer()->min(1)->description('What it costs each month, interest included, in centavos.'),
            'totalMonths' => $schema->integer()->min(1)->max(360)->description('The whole length of the plan, not the months left.'),
            'startMonth' => $schema->string()->description('YYYY-MM of the first payment.'),
            'inMinimum' => $schema->boolean()->description('Credit card only: true if the card counts it within its minimum payment.'),
            'status' => $schema->string()->enum(['active', 'paid_off']),
        ];
    }

    public function handle(Request $request, Projection $projection): ResponseFactory|Response
    {
        if (($refusal = $this->refuseWithoutWriteScope($request)) !== null) {
            return $refusal;
        }

        $user = $this->userFor($request);
        $planId = $request->get('planId');
        $plan = is_int($planId) ? $user->paymentPlans()->with('debt.cardDetail')->find($planId) : null;

        if ($plan === null) {
            return Response::error('No plan with that planId. Get ids from the plans in list_debts.');
        }

        $changes = $request->validate([
            'description' => ['sometimes', 'required', 'string', 'max:150'],
            'principalCentavos' => ['sometimes', 'required', 'integer', 'min:1', 'max:100000000000'],
            'monthlyAmountCentavos' => ['sometimes', 'required', 'integer', 'min:1', 'max:100000000000'],
            'totalMonths' => ['sometimes', 'required', 'integer', 'between:1,360'],
            'startMonth' => ['sometimes', 'required', 'date_format:Y-m'],
            'inMinimum' => ['sometimes', 'required', 'boolean'],
            'status' => ['sometimes', 'required', 'in:active,paid_off'],
        ]);

        $monthly = $changes['monthlyAmountCentavos'] ?? $plan->monthly_amount;
        $months = $changes['totalMonths'] ?? $plan->total_months;
        $principal = $changes['principalCentavos'] ?? $plan->principal;
        $interest = $plan->interest_type?->value;

        if (Arr::hasAny($changes, ['principalCentavos', 'monthlyAmountCentavos', 'totalMonths'])) {
            $withoutInterest = $projection->interestTypeOf($plan)->value === 'none'
                && $plan->principal === $plan->monthly_amount * $plan->total_months;

            if ($withoutInterest && ! isset($changes['principalCentavos'])) {
                $principal = $monthly * $months;
            }

            if ($plan->debt->cardDetail !== null) {
                $interest = $this->installmentInterest($principal, $monthly, $months);
            }
        }

        $form = $this->planForm($user, 'paymentPlan', $plan, [
            'description' => $changes['description'] ?? $plan->description,
            'principal' => $principal / 100,
            'monthly_amount' => $monthly / 100,
            'total_months' => $months,
            'start_month' => $changes['startMonth'] ?? $plan->start_month->format('Y-m'),
            'interest_type' => $interest,
            'in_minimum' => $changes['inMinimum'] ?? $plan->in_minimum,
            'status' => $changes['status'] ?? $plan->status->value,
        ]);

        $plan->update($form->planAttributes($projection));

        return $this->respond('Updated plan "'.$plan->description.'".', [
            'debtId' => $plan->debt_id,
            'plan' => $this->planRow($plan->refresh(), $projection, Carbon::today()),
        ]);
    }
}
