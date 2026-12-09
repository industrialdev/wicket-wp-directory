# Advance card templates

**Audience:** site administrators (no coding needed), developers
**Where:** Directories › edit a directory › **Card View** tab › **Layout: Advance**

The Standard layout covers most needs: you tick fields and the plugin lays them out. When a client wants a different arrangement (other labels, other order, extra text, a specific contact record), switch the card to **Advance** and write a short template instead.

## Switching to Advance

1. In the **Card View** tab, set **Layout** to **Advance**.
2. The template box fills in with a template that matches your current Standard settings. Edit it from there.
3. Watch the **live preview** above the tab as you type.
4. Click **Update** to save.

Good to know:
- **Until you edit the template, it follows the Standard settings.** If you switch to Advance but don't type anything, later changes to the checkboxes still update it.
- **Switching back to Standard** after editing asks for confirmation, because your template changes are lost.
- **An empty template** shows the Standard layout.
- Group directories in the Group List + Member List view have two cards (Group Card and Group Member Card). Each has its own Layout and template; pick one with **Card to set up**.

## The syntax

| You write | You get |
|---|---|
| `{{field}}` | The field's value (a *merge tag*). |
| Any other text | Shown as written. HTML is shown as text, not run. |
| `# ` at the start of a line | The card title (e.g. `# {{name}}`). |
| `## ` at the start of a line | A heading, e.g. a column title. |
| `[col]` … `[/col]` | A column. Columns that follow each other sit side by side. |
| One line | One row of the card. Blank lines are ignored. |

**Empty values tidy themselves up:**
- A line whose fields are all empty is left out, label and all. `Phone: {{phone}}` disappears when there's no phone.
- `, ` and ` | ` split a line into pieces that drop on their own, so `{{addresses[primary].city}}, {{addresses[primary].state_name}}` never ends in a stray comma.
- A column whose lines are all empty is left out.
- A line with a list field (emails, phones, addresses, employers…) repeats once per item.
- An unknown tag prints nothing. It never shows an error or the raw `{{tag}}`.

## Example

```
{{image}}
{{eyebrow}}
# {{name}}, {{designation}}
{{job_title}} | {{employer}}
Member ID: {{member_id}} | {{tiers}}
{{tag_chips}}
[col]
## Contact
Email: {{email}}
Phone: {{phone}}
[/col]
[col]
## Address
{{address}}
[/col]
{{website_button}}
```

- `{{image}}` as the first line sits beside the content, like the Standard card.
- A tag on a line by itself (like `{{tag_chips}}`, `{{address}}` or `{{website_button}}`) prints its full block form: chips, a formatted address, buttons.

## Choosing fields

You don't need to remember tag names. Use **Select a Field…** above the template to insert one at the cursor. Fields are grouped: Profile, Group, Addresses, Email, Phone, Website, Membership, Connections, Data Fields and Custom Fields.

**Common tags**

| Card | Tags |
|---|---|
| All | `name`, `image`, `eyebrow`, `member_id`, `tiers`, `tag_chips`, `address`, `email`, `phone`, `website`, `website_button` |
| Individual / Group Member | `salutation`, `given_name`, `middle_name`, `family_name`, `suffix`, `designation`, `job_title`, `employer` |
| Group Member only | `group_member_role`, `group_member_status`, `group_member_status_pill`, `group_member_start_date`, `group_member_end_date` |
| Organization | `org_type`, `description`, `org_contact`, `org_contact[1].name`, `org_contact[1].title`, `org_contact[1].email`, `org_contact[1].phone` |
| Group | `group_type`, `description`, `group_status`, `group_status_pill`, `group_active_member_count`, `group_active_members`, `view_members_button` |

Friendly aliases also work, e.g. `first_name`, `last_name`, `title`, `company`, `logo`, `member_count`, `role`.

### Use Custom Field Path

For anything not in the picker, click **Use Custom Field Path** and type the tag without the braces:

| Path | Prints |
|---|---|
| `data_fields.schema_key.field` | Any Wicket data field. Choice fields show their label. |
| `emails[type=work].address` | A specific contact record. Works for `emails`, `phones`, `addresses` and `websites`. |
| `phones[primary].number_international_format` | The primary phone number. |
| `addresses[primary].city` | The primary address's city (also `address1`, `state_name`, `zip_code`, `country_name`). |
| `extra.key` | A value a developer adds in code (listed under **Custom Fields**). |

Contact record options, comma-separated inside `[ ]`: `primary` (primary only), `consent` (flagged "Show in Directory" only), `type=work` (a type slug). These read the record directly, whatever the card's contact checkboxes say.

## Tips

- Start from the generated template, change a little at a time and watch the preview.
- Turning on a field in the template is enough: you don't also need to tick it in Standard.
- If a field you expect is blank, check the record in Wicket, then check the contact options (primary / Show in Directory).
- Keep it short. Cards sit in a list and are read at a glance.
