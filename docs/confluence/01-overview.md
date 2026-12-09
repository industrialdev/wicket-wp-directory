# Wicket Directory: Overview

**Audience:** everyone (admins, content editors, developers)
**Plugin:** `wicket-wp-directory` (requires `wicket-wp-base-plugin`, PHP 8.3)
**Status:** in development, no release yet

## What it is

Wicket Directory adds public, searchable directories of **Individuals**, **Organizations** and **Groups** from the Wicket member data platform (MDP) to a WordPress site.

Visitors can search by keyword and location, filter, sort and page through the results. The data comes live from Wicket, so the directory stays current without anyone editing pages.

It replaces the member-directory page templates that each client used to have built into their child theme. Those were copied per client, hard-coded, uncached and hard to change. A directory is now set up once in WP Admin, with no code.

## How it works, in two steps

1. **Set up a directory** under **WP Admin › Directories**. Choose its type, who is listed, what each card shows and which filters visitors get. Publish it.
2. **Place it on a page** with the **Wicket Directory** block. Pick the directory, then choose the per-page options: sort order, results per page, and which search and filter controls are shown.

One directory can be placed on many pages, each with its own display options. Two directories can sit on the same page.

## Directory types

| Type | Lists | Typical use |
|---|---|---|
| **Individual** | People | Member directory, "Find a professional" |
| **Organization** | Organizations | Member company directory, supplier list |
| **Group** | Groups (committees, chapters, boards) and, optionally, their members | Committee list, "Who's on the Board" |

## What visitors see

- A search bar: keyword search, and location search (city or province/state) for Individual and Organization directories.
- A **Refine Results** panel with the filters the admin chose (for example membership tier, organization type, or any choice field from Wicket).
- An **Order by** menu and a results count ("Displaying 1–6 of 120").
- A list of cards, then pagination.

Search, filters and paging are in the page address, so a filtered result can be bookmarked or shared as a link. It works without JavaScript.

## Key features

- **Eligibility rules:** list only active members, only certain membership tiers or organization types, or only records that opted in through a data field.
- **Configurable cards:** tick what each card shows (name parts, job title, employer, membership tier, address, email, phone, website, logo or profile image, tags and more).
- **Contact info rules:** for each contact field, choose the type and whether to show only records flagged "Show in Directory" or marked primary.
- **Advance card layouts:** for a custom layout, write a simple card template with `{{field}}` merge tags instead of using the checkboxes.
- **Live card preview** in the admin while you set up the card.
- **Group member lists:** show a group's members, or let visitors open each group's members from the group list.
- **Organization Contact** and **Employer** columns on cards.
- **Caching:** results are cached for 10 minutes by default; clicking **Update** on a directory refreshes them.
- **French:** visitor-facing text is translated into Canadian French.
- **Theme-friendly:** follows the Wicket theme's colours and spacing, and also works on non-Wicket themes.
- **Developer hooks** to change queries, card data, templates and to add filters from code.

## Where to go next

| I want to… | Read |
|---|---|
| Create or change a directory | *Setting up a directory* |
| Put a directory on a page | *Adding a directory to a page* |
| Design a custom card layout | *Advance card templates* |
| Fix something that looks wrong | *FAQ and troubleshooting* |
| Extend it with code | *Developer guide* |
