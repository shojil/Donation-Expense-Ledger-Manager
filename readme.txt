=== Donation & Expense Ledger Manager ===
Contributors: shojil
Tags: ledger, donations, accounting, expenses, finance
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Manage categorized credited/withdraw ledger entries in WordPress admin and display monthly summaries with opening and closing balances on any page.

== Description ==

Donation & Expense Ledger Manager (developed by Shoaib Jilani for Xavia360.org) provides a clean, lightweight way to record date-wise financial entries grouped by custom types (such as Food Donations, Cloth Donations, or Society Maintenance) and publish transparent monthly ledgers on your WordPress pages.

**Key Features:**

* **Custom Types:** Create and manage unlimited categories/types to organize your records.
* **Admin Entry Management:** Add, search, filter, edit, and delete date-wise entries with description, amount, and Credited/Withdraw classification, plus filtered CSV export.
* **Base Year Setting:** Automatically populates a Base Year dropdown from all unique years found in your saved entry dates.
* **Currency & Position:** Configure the currency symbol/code (default `Rs`) and choose whether it displays before (left) or after (right) amounts.
* **Flexible Page Mapping:** Map each Type to any published WordPress page. You can also assign multiple Types to the same page.
* **Shortcode Fallback:** Use `[xavia360_ledger]` (with optional `page_id` and `type_id` attributes) in page builders, widgets, or custom templates that bypass `the_content`.
* **Configurable CSV Exports:** Enable or disable public frontend CSV downloads from **Settings & Mapping** (**Export All CSV** and per-type **Export CSV**), with spreadsheet formula neutralization.
* **Monthly Financial Summaries:** On the frontend, visitors can filter by Year and Month to view entries alongside **Month Starting Balance**, **Total Credited**, **Total Withdrawal**, and **Closing Balance**.
* **Independent Pagination:** Paginates at 50 items per page, with separate pagination controls when multiple Types share the same page.

== Installation ==

1. Upload the `xavia360-ledger-manager` folder to the `/wp-content/plugins/` directory, or install the plugin ZIP through the WordPress admin **Plugins -> Add New -> Upload Plugin** screen.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Navigate to **Ledger Manager -> Manage Types** to create your categories (e.g., Food Donations, Society Maintenance).
4. Go to **Ledger Manager -> Entries** to add your date-wise Credited or Withdraw records.
5. Go to **Ledger Manager -> Settings & Mapping** to choose your **Base Year**, configure currency and placement, toggle frontend CSV downloads, and map each Type to a WordPress page.

== Frequently Asked Questions ==

= Can I show multiple Types on the same page? =
Yes. In **Settings & Mapping**, select the same WordPress page for multiple Types. Each Type will appear in its own section with independent totals and 50-item pagination.

= How do I change the currency or move it after the amount? =
Go to **Ledger Manager -> Settings & Mapping**, update **Currency Symbol / Code** (default is `Rs`), and select **Before amount (Left)** or **After amount (Right)**.

= How do I use the [xavia360_ledger] shortcode? =
Place `[xavia360_ledger]` on a page or inside a page builder/template that bypasses `the_content`. Optional attributes:
* `page_id`: Render ledgers mapped to a specific page ID (defaults to the current page).
* `type_id`: Render only one mapped Type ID on that page.

The plugin automatically avoids duplicate output when the shortcode is used inside a mapped page's `the_content` flow.

= How do I turn off frontend CSV downloads? =
Go to **Ledger Manager -> Settings & Mapping** and uncheck **Enable public frontend CSV downloads**. When disabled, the CSV export buttons are hidden on mapped pages and public frontend CSV export requests via `admin-post.php` are blocked. Password-protected pages are also excluded from frontend ledger rendering and CSV exports.

= How is the Month Starting Balance calculated? =
The starting balance is the sum of all `Credited` entries minus all `Withdraw` entries recorded for that Type **before** the 1st day of the selected month and year.

= What happens when I delete a Type? =
Deleting a Type removes the Type and all ledger entries associated with it.

= What happens when I upgrade from an older lm_ version? =
A versioned database upgrade routine (`xavia360_lm_db_version`) migrates legacy `lm_types` / `lm_entries` rows and options (`lm_base_year`, `lm_page_mappings`) into `xavia360_lm_*` without overwriting existing newer IDs.

= What happens when I uninstall the plugin? =
All custom database tables (`xavia360_lm_types` and `xavia360_lm_entries`) and plugin options (`xavia360_lm_base_year`, `xavia360_lm_page_mappings`, `xavia360_lm_db_version`, `xavia360_lm_enable_frontend_csv`, `xavia360_lm_currency`, and `xavia360_lm_currency_position`) are removed via `uninstall.php`.

== Screenshots ==

1. Admin Entries screen with search, filtering, CSV export, and add/edit form.
2. Manage Types screen for creating donation or expense categories.
3. Settings & Mapping screen for Base Year selection, currency settings, CSV export toggle, and page assignments.
4. Frontend monthly ledger view with summary totals, CSV export buttons, and pagination.

== Changelog ==

= 1.0.0 =
* Initial release.
* Added custom database tables (`xavia360_lm_types`, `xavia360_lm_entries`) and versioned upgrade routine.
* Added admin CRUD with date validation, search, filtering, CSV export, and 50-item pagination.
* Added Base Year setting, currency symbol/position settings (`Rs` before by default), Type-to-Page mapping, and public frontend CSV download toggle.
* Added `[xavia360_ledger]` shortcode fallback, password-protection checks, and prefixed `xavia360-lm-*` styles.

== Upgrade Notice ==

= 1.0.0 =
Initial release of Donation & Expense Ledger Manager.
