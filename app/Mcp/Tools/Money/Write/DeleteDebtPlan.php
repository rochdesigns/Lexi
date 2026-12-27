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
class DeleteDebtPlan extends WriteTool
{
    protected string $name = 'delete_debt_plan';

    protected string $description = 'Permanently delete one payment plan or card installment, by its id from the plans in list_debts. Use it for a plan entered by mistake or a conversion the bank reversed. A plan with payments recorded against it is rejected: set its status to paid_off with update_debt_plan instead. For a plan made with convertFromRevolving, pass restoreToRevolvingCentavos to put the principal back on the card. A fee charged with the plan stays: remove it with delete_transaction. This cannot be undone: confirm with the user first. To remove the whole debt use delete_debt.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'planId' => $schema->integer()->required()->description('The plan to delete, from the plans in list_debts.'),
            'restoreToRevolvingCentavos' => $schema->integer()->min(1)->description('Credit card only: the amount to add back to the card\'s revolving balance, in centavos (100 centavos = 1 PHP). Leave out to leave that balance as it is.'),
        ];
    }

    public function handle(Request $request, Ledger $ledger): ResponseFactory|Response
    {
        if (($refusal = $this->refuseWithoutWriteScope($request)) !== null) {
            return $refusal;
        }

        $planId = $request->get('planId');
        $plan = is_int($planId) ? $this->userFor($request)->paymentPlans()->with('debt.cardDetail')->find($planId) : null;

        if ($plan === null) {
            return Response::error('No plan with that planId. Get ids from the plans in list_debts.');
        }

        $data = $request->validate([
            'restoreToRevolvingCentavos' => ['nullable', 'integer', 'min:1', 'max:100000000000'],
        ]);
        $restore = $data['restoreToRevolvingCentavos'] ?? 0;
        $card = $plan->debt->cardDetail;

        if ($card === null && $restore > 0) {
            return Response::error('restoreToRevolvingCentavos is for credit cards only.');
        }

        if ($plan->payments()->exists()) {
            return Response::error('That plan has recorded payments, so it cannot be deleted. Use update_debt_plan with status paid_off instead.');
        }

        $unlinked = $plan->debt->payments()->whereNull('payment_plan_id')->count();

        $ledger->removePlan($plan, $restore);

        return $this->respond('Deleted plan "'.$plan->description.'".'.($unlinked > 0 ? ' The debt has '.$unlinked.' payment(s) not linked to any plan; they were kept.' : ''), [
            'debtId' => $plan->debt_id,
            'plan' => ['id' => $plan->id, 'description' => $plan->description],
            'revolvingBalanceAfter' => $card?->refresh()->revolving_balance,
            'unlinkedPayments' => $unlinked,
        ]);
    }
}
