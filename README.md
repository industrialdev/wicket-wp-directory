# Wicket Directory

Configurable public directories of **Individuals**, **Organizations** and **Groups** from the Wicket member data platform (MDP). Visitors can search, filter, sort and page through them, and open a group's member list. Admins set up a directory once in WP Admin and place it on any page with the **Wicket Directory** block. Each card is built from toggles or, in Advance mode, from a `[col]` / `{{field}}` template, with a live preview on the edit screen.

> **Status: in development, no release yet.** The MVP plan is in [docs/engineering/mvp-plan.md](docs/engineering/mvp-plan.md). The build tickets are in [docs/engineering/mvp-tickets.md](docs/engineering/mvp-tickets.md), [docs/engineering/phase-2-tickets.md](docs/engineering/phase-2-tickets.md) and [docs/engineering/filter-tickets.md](docs/engineering/filter-tickets.md) (done: the membership tier and status filters, F.1 and F.2, the wider data-field filter, F.3, the group filters, F.4, the group directory filters, F.5, and the `wicket_directory/facets` hook for filters from code, F.6, are built, and F.7 accepted them). Hooks and the architecture are in [AGENTS.md](AGENTS.md).

## Requirements

- WordPress 6.6+
- PHP 8.3+
- Wicket Base plugin active

## Installation

```bash
cd wp-content/plugins
git clone https://github.com/industrialdev/wicket-wp-directory.git
cd wicket-wp-directory
composer install
composer setup-hooks
```

Activate through WordPress Admin → Plugins.

## Development

```bash
composer install       # Install dependencies (including dev)
composer cs:lint       # Check code style (dry run)
composer cs:fix        # Fix code style
composer production    # Fix style → remove dev deps → optimise autoloader
```

Tests live in the shared QA suite (`wicket-warden`), not in this repo.
