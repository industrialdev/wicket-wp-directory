# Wicket Directory: FAQ and troubleshooting

**Audience:** site administrators, support, developers

## The directory doesn't show on the page

- **Is the directory published?** Drafts, pending and trashed directories show nothing to visitors. In the editor, the block shows a notice. Check **Directories › All Directories**: a row that says "Not shown on the site" isn't published.
- **Is the block pointing at the right directory?** Open the page in the editor and check **Select a Directory** in the sidebar.
- **Is the base plugin active?** Wicket Directory needs `wicket-wp-base-plugin`. Without it, an admin notice appears and the plugin does nothing.

## A member is missing from the directory

Check each eligibility rule on the directory against the member's record in Wicket:

1. **Only list active members**: does the member have an *active* membership?
2. **Membership tiers**: is their membership in one of the chosen tiers?
3. **Organization types** (organization directories): is the organization of a chosen type?
4. **Opt-in data field**: does the record have exactly that value in that data field?
5. **Caching**: results refresh every 10 minutes by default. Click **Update** on the directory to refresh now.

## A card shows the wrong email, phone, address or website (or none)

The contact rules on the **Card View** tab decide which record shows:

- **Type** must match the record's type in Wicket (or be *Any type*).
- **Only show if flagged "Show in Directory"** hides records the member didn't flag.
- **Only show if primary** hides non-primary records. Websites have no primary flag.

The hint under each rule explains in plain words which record will be picked. Use the **live preview** and **Next record** to check a few members.

## What does search look at?

**Keyword**

- **Individuals and group members:** name, exact member ID, and email if the card shows emails. Group members can also be found by role.
- **Organizations:** name, exact ID, organization type, and the description and email if the card shows them. Types and descriptions need at least 3 letters.
- **Groups:** name.
- **Emails:** without an `@`, only the start of the address matches (`jane` finds `jane@example.com`; `example` doesn't). With an `@`, any part does (`@example.com`).

**Location**

- City, or province / state, as a name (`Ontario`) or a code (`ON`).
- It only looks at addresses the card's **Address** rule can show. If the card hides addresses, location search still works on the ones the rule would pick. Turn on **Hide Location Search** on the block if you don't want that.

## A filter isn't showing for visitors

- The block may have **Hide Filters** on. Check the block sidebar.
- The Filters tab marks filters that can't show:
  - **Not available:** the field has no list of choices in Wicket.
  - **Not shown:** another setting rules it out. For example, **Membership status** needs **Only list active members** unticked, and **Group status** / **Member status** need their setting to be **All**.
- With no filters configured, there is no Refine Results panel at all.

## I changed a setting but the site looks the same

- Did you click **Update** on the directory? The live preview doesn't save.
- Is a page cache or CDN in front of the site? Purge it.
- Search, filter and card settings are on the **directory**. Display options (results per page, sort, which search and filter controls show) are on each **block**.

## "The directory is unavailable right now"

The site couldn't reach Wicket, or Wicket returned an error. Visitors see this message instead of results. Try again in a few minutes. If it continues, a developer can check the logs (source `wicket-directory`) and the site's Wicket API settings.

## Group directory: "View Members" is missing

- The **Default view** must be **Group List + Member List**.
- The **View Members button** must be ticked on the Group Card.

## Group directory: a group's member list is empty

- Check **Group member status** (Active / Inactive / All).
- Inactive lists only people whose terms in the group have **all** ended.
- The group itself must pass the directory's **Group status**, **Group types** and **Groups which shouldn't be displayed** rules.

## Changing the type wiped my settings

That's expected. Changing the **Type** and saving resets the card settings, filters and membership tiers to the new type's defaults, because they don't carry over between types. Developer notes are kept.

## The site is in French but some text is in English

- Visitor text from the plugin is translated into Canadian French. Admin screens and the block editor stay in English.
- **Not translated by the plugin:** filter labels and website button labels an admin typed in, the text in an Advance card template, and labels that come from Wicket (these follow Wicket's own translations).
- A site translation (e.g. Loco Translate) overrides the bundled French.

## Something in "Custom Code" is changing the directory

If **All Directories** shows a **Custom Code** label, a theme or plugin changes that directory through code. Read the **Developer notes** on its **Developer** tab, and talk to a developer before changing the directory's slug or type.
