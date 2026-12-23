# Setting up a directory

**Audience:** site administrators
**You need:** an Administrator account (directories need the `manage_options` capability)

A directory is a saved set of rules: who is listed, what each card shows and which filters visitors can use. You set it up once, then place it on pages with the **Wicket Directory** block (see *Adding a directory to a page*).

## Create a directory

1. In WP Admin, go to **Directories › Add New Directory**.
2. Enter a name, for example *Individual Members*. Visitors don't see it; it's how you find the directory in the block's picker. The name is required: without one, WordPress won't publish, update or save the directory as a draft.
3. Fill in the **Directory settings** box (below).
4. Click **Publish**.

**Only published directories show on the site.** A draft, pending or trashed directory shows nothing to visitors, even if a page's block still points at it. Editors see a notice in the block instead.

**All Directories** lists every directory with its **Type** and **Status**. Rows that aren't published say "Not shown on the site".

## The Directory settings box

The box has the directory panels at the top, then three tabs: **Card View**, **Filters** and **Developer**.

### Type

Choose **Individual**, **Organization** or **Group**.

> **Changing the type resets the card settings, the filters and the membership tiers** to the new type's defaults when you save. A warning appears as soon as you change it. Some pickers (tiers, groups) only fill in after you save with the new type.

### Who is listed (Individual and Organization)

| Setting | What it does |
|---|---|
| **Membership tiers** | List only members of these tiers. Leave empty for any tier. |
| **Organization types** *(Organization only)* | List only organizations of these types. Leave empty for every type. |
| **Membership › Only list active members** | On by default. Untick to also list people or organizations without an active membership. |
| **Opt-in data field** | List only records whose Wicket data field has a given value, e.g. schema key `orgmemberdir`, field `optin`, value `true`. Leave any of the three empty to turn the opt-in off. Use letters, numbers, `_` and `-` only. |

These rules are always applied. Visitors can't switch them off.

### Who is listed (Group)

| Setting | What it does |
|---|---|
| **Default view** | **Group List**: groups only. **Group Members**: the members of one group. **Group List + Member List**: the groups, and each card's **View Members** button opens that group's members on the same page, with a link back. |
| **Group** *(Group Members view)* | The group whose members are shown. |
| **Group member status** *(views with member lists)* | **Active**, **Inactive** (people whose terms in the group have all ended) or **All**. |
| **Group status** | List only Active, Inactive or All groups. A group that isn't listed can't be reached through a link either. |
| **Group types** | List only groups of these types. Leave empty for every type. |
| **Groups which shouldn't be displayed** | These groups are never listed, whatever their status and type. |

## Card View tab

This tab decides what each result card shows. At the top is a **live preview** of one card, using your unsaved settings. Switch between Desktop, Tablet and Mobile widths, and step through records with **Previous record** / **Next record**. Nothing is saved until you click **Update**. If Wicket has no matching record, the preview shows a made-up sample and says so.

### Layout: Standard or Advance

- **Standard** (default): tick the fields you want in the checklist. The plugin lays the card out for you.
- **Advance**: write your own card layout with merge tags. See *Advance card templates*.

### Card details (Standard)

Tick a field to show it. Some fields reveal extra options when ticked.

**Individual cards**

| Field | Notes |
|---|---|
| Salutation, Middle name, Suffix | Parts of the name. |
| Designation | Shown after the name: "Jane Doe, PhD". The person's **Post-nominal** from their MDP profile. Greyed out when post-nominals aren't enabled in your MDP environment. |
| Job title | |
| Employer | The organizations the person has an active relationship with, under the job title. Choose relationship types (none = any) and whether to show the relationship type. Up to 5 per card. |
| Member ID | |
| Membership tier | |
| Eyebrow | A data field shown above the name, e.g. a business type. |
| Tags | Data fields shown as tags under the name. Choice fields show their labels. |
| Profile image | Choose where it comes from (see *Image sources* below). |
| Address, Email, Phone, Website | Contact fields (see *Contact rules* below). |

**Image sources** (Profile image and Logo)

- **Stored in the MDP**: the photo or logo on the MDP profile. Can't be chosen when photos aren't enabled in your MDP environment.
- **Stored in WordPress**: the image uploaded on this site through the Account Centre. The Account Centre's default picture isn't shown.
- **MDP, or WordPress when the MDP has none**: checked card by card.

**Organization cards**

| Field | Notes |
|---|---|
| Organization type | Shown under the name. |
| Description | Long descriptions get a **Show more** link. |
| Logo | Choose where it comes from (see *Image sources* below). |
| Member ID, Membership tier, Eyebrow, Tags | As above. |
| Address, Email, Phone, Website | Contact fields. |
| Organization Contact | People to contact about the organization, in their own column. Source **Membership Owner** (the owner of the active membership) or **Relationship Types** (everyone with an active relationship of the chosen types, up to 10 per card). Choose what each contact shows: name, job title, email, phone and, for Relationship Types, the relationship type. Hidden on a card when nobody qualifies. |

**Group cards**

| Field | Notes |
|---|---|
| Status | Active or Inactive, next to the name. |
| Group type | |
| Description | With **Show more**. |
| Active member count | Counts each active member once. |
| View Members button | Opens the group's member list. Only shown in the **Group List + Member List** view. If it's off, visitors can't reach the member lists. |

**Group Member cards** (a group directory's member lists) have the individual card's fields plus **Role**, **Member status**, **Start date** and **End date** ("Present" while the term has no end date). Contact details start off, because the list is public.

In the **Group List + Member List** view, a **Card to set up** switch above the tabs picks which card (Group Card or Group Member Card) the Card View and Filters tabs are editing.

> Fields marked "Adds one API request per page of results" (tier, employer, member count, contacts, role/status/dates) make the page a little slower to load the first time. Results are cached, so later views are fast.

### Contact rules

Address, Email, Phone and Website each have:

| Option | Meaning |
|---|---|
| **Type** | **Any type**, or a specific type from Wicket (e.g. Work, Home). |
| **Only show if flagged "Show in Directory"** | Use only records the member marked to show in directories. |
| **Only show if primary** | Use only the member's primary record. Websites have no primary flag. |
| **Format** *(Address)* | Full address; City, province/state, country; or City, province/state. |
| **Button label** *(Website)* | The button text. Empty = "Visit Website". |

A hint under each rule explains, in plain words, which record will show.

## Filters tab

Filters appear in the visitor's **Refine Results** panel in the order listed here.

1. Click **Add filter field…** and pick a field (the list is searchable).
2. Optionally type a **Label**. An empty label shows the field's own name.
3. Reorder with **Move up** / **Move down**, or **Remove** a filter.
4. Click **Update**.

With no filters, visitors see no Refine Results panel.

**Available filters**

| Filter | Directory types |
|---|---|
| Any Wicket data field with a fixed list of choices, or a yes/no field (including conditional fields and repeater subfields) | Individual, Organization, Group member lists |
| Organization type | Organization |
| Membership tier | Individual, Organization, Group member lists |
| Membership status (Active / Not active) | Same. Only offered when **Only list active members** is unticked. |
| Group, Group role, Group type | Individual (choose which groups, roles or types visitors may pick from) |
| Group type | Group list |
| Group status | Group list, only when **Group status** is All |
| Member status, Role | Group member lists; Member status only when **Group member status** is All |

Notes:
- A repeater filter (shown as "Repeater › Field") matches when any of a record's rows holds a chosen value.
- The Groups filters match one active group membership: Group role "Chair" with Group "Board" finds the Board's chairs.
- A filter marked **Not shown** or **Not available** explains why visitors won't see it.

Whether the keyword search, location search, filters and Order by are **shown** is set on each block, not here.

## Developer tab

For the record only: nothing here changes what visitors see.

- **This directory runs custom code**: tick it when a developer has changed this directory through code. All Directories then shows a **Custom Code** label next to it, so nobody is surprised.
- **Developer notes**: where the code lives and what it changes. Only admins see them.
- **Hook reference**, **Registered custom fields** and **Registered custom filters**: reference lists for developers.

> Some developer hooks use the directory's **slug** (its URL name). Changing the slug of a directory that has custom code can stop that code from running. Check with a developer first.

## Caching and refreshing

Results are cached for 10 minutes by default. The **Publish** box says how often results refresh from Wicket.

**To refresh now, click Update.** You don't need to change anything. This is useful after a member's details change in Wicket and you want to see it right away.
