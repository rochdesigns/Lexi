<?php

namespace App\Mcp\Tools\Money\Write;

use App\Http\Requests\Money\PaymentPlanRequest;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Validation\ValidationException;

/**
 * Validates a payment plan through the app's plan form, shared by adding a plan
 * and editing one. The form takes pesos, so amounts are converted on the way in.
 */
trait PlanRules
{
    /**
     * @param  array<string, mixed>  $input  in the form's field names and pesos
     */
    protected function planForm(User $user, string $parameter, mixed $model, array $input): PaymentPlanRequest
    {
        $form = PaymentPlanRequest::create('/', 'POST', $input);
        $route = (new Route('POST', '/', []))->bind($form);
        $route->setParameter($parameter, $model);
        $form->setContainer(app())->setRedirector(app('redirect'))->setUserResolver(fn () => $user)->setRouteResolver(fn () => $route);
        $form->validateResolved();

        return $form;
    }

    /**
     * A card installment that repays more than was borrowed carries add-on
     * interest, and one cannot repay less: the same rules create_debt applies.
     */
    protected function installmentInterest(?int $principal, int $monthlyAmount, int $totalMonths): ?string
    {
        $repaid = $monthlyAmount * $totalMonths;

        if ($principal !== null && $principal > $repaid) {
            throw ValidationException::withMessages([
                'principal' => "The amount borrowed ({$principal} centavos) is more than you will pay back ({$repaid} centavos).",
            ]);
        }

        return $principal !== null && $principal < $repaid ? 'add_on' : null;
    }
}
