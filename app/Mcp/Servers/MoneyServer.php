<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\Money\GetMoneyOverview;
use App\Mcp\Tools\Money\ListAccounts;
use App\Mcp\Tools\Money\ListBills;
use App\Mcp\Tools\Money\ListCategories;
use App\Mcp\Tools\Money\ListDebts;
use App\Mcp\Tools\Money\ListGoals;
use App\Mcp\Tools\Money\ListIncomeSources;
use App\Mcp\Tools\Money\ListTransactions;
use App\Mcp\Tools\Money\Write\AddDebtPlan;
use App\Mcp\Tools\Money\Write\AdjustAccountBalance;
use App\Mcp\Tools\Money\Write\CreateBill;
use App\Mcp\Tools\Money\Write\CreateDebt;
use App\Mcp\Tools\Money\Write\DeleteBill;
use App\Mcp\Tools\Money\Write\DeleteDebt;
use App\Mcp\Tools\Money\Write\DeleteDebtPlan;
use App\Mcp\Tools\Money\Write\DeleteTransaction;
use App\Mcp\Tools\Money\Write\RecordDebtPayment;
use App\Mcp\Tools\Money\Write\RecordTransaction;
use App\Mcp\Tools\Money\Write\UpdateBill;
use App\Mcp\Tools\Money\Write\UpdateDebt;
use App\Mcp\Tools\Money\Write\UpdateDebtPlan;
use App\Mcp\Tools\Money\Write\UpdateTransaction;
use Laravel\Mcp\Server;

class MoneyServer extends Server
{
    /**
     * The read-only tools, offered to every connection. A tool that writes does not belong here: it goes in WRITE_TOOLS.
     *
     * @var list<class-string<Server\Tool>>
     */
    public const TOOLS = [
        GetMoneyOverview::class,
        ListAccounts::class,
        ListBills::class,
        ListIncomeSources::class,
        ListGoals::class,
        ListDebts::class,
        ListTransactions::class,
        ListCategories::class,
    ];

    /**
     * The tools that record, edit or delete entries. Offered only to a token with the mcp:write scope.
     *
     * @var list<class-string<Server\Tool>>
     */
    public const WRITE_TOOLS = [
        RecordTransaction::class,
        RecordDebtPayment::class,
        CreateDebt::class,
        UpdateTransaction::class,
        UpdateDebt::class,
        DeleteDebt::class,
        CreateBill::class,
        UpdateBill::class,
        DeleteBill::class,
        AddDebtPlan::class,
        UpdateDebtPlan::class,
        DeleteDebtPlan::class,
        AdjustAccountBalance::class,
        DeleteTransaction::class,
    ];

    protected string $name = 'Lexi Money';

    protected string $version = '1.0.0';

    protected string $instructions = 'Access to the signed-in user\'s Lexi Money data. Reading is always available; the record_*, create_*, add_*, update_*, adjust_* and delete_* tools only exist when the user allowed recording; they add entries, edit an existing transaction, debt, payment plan or bill, match an account to its real balance (adjust_account_balance), and the delete_* tools remove a transaction, debt, payment plan or bill for good, so confirm with the user first. Expense categories include the user\'s own custom ones, from list_categories. Amounts are integer centavos in PHP. Start with get_money_overview for questions about cash flow or what is safe to spend; use the list_* tools for detail.';

    /** @var array<int, class-string<Server\Tool>> */
    protected array $tools = [...self::TOOLS, ...self::WRITE_TOOLS];
}
