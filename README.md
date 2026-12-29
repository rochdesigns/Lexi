# Lexi

Lexi is a personal organizer for your day and your money. It puts your calendar, tasks and debts in one private place. You enter everything yourself, and nothing connects to a bank.

## What it does

**Day**

- Today page with the day's schedule and tasks, plus a vision board
- Calendar with repeating, all-day and multi-day events
- Tasks grouped into sections you can rename, color and reorder

**Money** (amounts are in Philippine pesos)

- Overview of what is safe to spend this month after bills, debt payments and savings
- Debts: credit cards, loans, buy now pay later, and money owed to people, with payment plans and payment history
- Cash flow calendar of income, bills and due dates
- Transactions, with card statement import
- Plan page for an emergency buffer, savings goals, spending limits and what-if checks

**MCP server**

AI assistants that support the [Model Context Protocol](https://modelcontextprotocol.io) can read your money data through `/mcp/money`, after you sign in and approve access. Adding, editing and deleting need a separate permission.

Health, Habits, Notes, Journal, Meals, Groceries, Pets and Photos are placeholders for now.

## Built with

- PHP and Laravel 13
- Vue 3, Inertia 3, TypeScript and Tailwind CSS 4
- SQLite by default
- Pest and Larastan for tests and static analysis

Lexi was built with [Claude Code](https://claude.com/claude-code), Anthropic's AI coding tool. The design specs and build plans are in [`docs/superpowers`](docs/superpowers), and the instructions Claude Code follows are in [`CLAUDE.md`](CLAUDE.md). Some of the older specs describe features that have since been replaced.

## Run it locally

You need PHP 8.4.1 or newer, Composer, and Node.js 22.

```bash
git clone https://github.com/rochdesigns/Lexi.git
cd Lexi
composer setup
php artisan db:seed
composer dev
```

Open http://localhost:8000 and log in with the demo account:

- Email: `elle@example.com`
- Password: `password`

The demo account has sample events and tasks. The Money pages start empty.

`composer setup` installs dependencies, creates `.env` and the database, and builds the frontend. Local email is written to `storage/logs/laravel.log`, which is where to find the verification link if you register a new account.

If your browser won't stay logged in over plain `http`, set `SESSION_SECURE_COOKIE=false` in `.env`.

## Tests

```bash
php artisan test      # tests only
composer ci:check     # everything CI runs: linting, formatting, types and tests
```

The image upload tests need PHP's GD extension.

## Where to start reading

- [`app/Services/Money/StatementImport.php`](app/Services/Money/StatementImport.php) imports a card statement without counting a charge twice. Its tests are in [`StatementImportTest.php`](tests/Feature/Money/StatementImportTest.php).
- [`app/Services/Money/Projection.php`](app/Services/Money/Projection.php) holds the money projections, such as safe to spend and payoff dates.
- [`app/Mcp`](app/Mcp) holds the MCP server and its tools.
- [`GLOSSARY.md`](GLOSSARY.md) defines the money terms used in the code.
