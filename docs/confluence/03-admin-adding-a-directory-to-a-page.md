# Adding a directory to a page

**Audience:** site administrators and content editors
**Before you start:** the directory must exist and be **published** (see *Setting up a directory*).

The **Wicket Directory** block is the only way to put a directory on a page. There is no shortcode.

## Add the block

1. Edit the page in the block editor.
2. Click **+** and search for **Wicket Directory** (it's in the **Wicket** category).
3. In the block, or in the sidebar under **Directory**, choose the directory from **Select a Directory**. Only published directories are listed.
4. The block shows a live preview of the directory. Links and buttons in the preview don't do anything in the editor.
5. Set the options below in the sidebar, then **Update** the page.

You can place the same directory on several pages with different options, or two different directories on one page.

## Block options (sidebar › Directory)

| Option | What it does | Default |
|---|---|---|
| **Default Sort Order** | The order results load in. Individuals: First Name or Last Name, A–Z or Z–A. Organizations and groups: Name A–Z or Z–A. Visitors can still change it with **Order by**. | First Name (A–Z) / Name (A–Z) |
| **Number of Results to Display** | Results per page, 1–50. | 6 |
| **Hide Keyword Search** | Removes the keyword box. | Off |
| **Hide Location Search** | Removes the location box. Not offered for group directories. | Off |
| **Hide Filters** | Removes the **Refine Results** panel. | Off |
| **Hide Order By** | Removes the **Order by** menu. | Off |
| **Collapse Refine Results by default on mobile/tablet** | Starts the filter panel closed on small screens. | Off |

## Group directories: Group Member List options

A group directory whose **Default view** is **Group Members** or **Group List + Member List** gets a second sidebar panel, **Group Member List**. It controls the member list on its own:

| Option | What it does |
|---|---|
| **Number of Results to Display** | Members per page. Reset it to use the group list's number. |
| **Default Sort Order** | First Name or Last Name, A–Z or Z–A. |
| **Hide "Back to Directory" Link** | The link back to the group list. Only in the Group List + Member List view. |
| **Hide Group Description** | The group's description above its members. |
| **Hide Keyword Search**, **Hide Location Search**, **Hide Filters**, **Hide Order By** | As above, for the member list. |
| **Collapse Refine Results by default on mobile/tablet** | As above, for the member list. |

In the **Group Members** view the page shows only the member list, so the main **Directory** panel holds just the directory picker.

## Good to know

- **The preview matches the live page.** The editor and the site use the same code to build the directory.
- **If the block shows a notice** saying the directory is no longer published, publish it again or pick another one. Visitors see nothing in that spot until you do.
- **Search links can be shared.** A visitor's search, filters, sort and page are in the address bar.
- **Filter and card changes are made on the directory, not the block.** The block only controls how the directory is displayed on that page.
