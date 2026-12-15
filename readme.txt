=== AJSB Woo Bulk Product Editor ===
Contributors: atishbachhar
Author: Shuddha Coding
Author URI: https://shuddha.co.in/
Tags: woocommerce, bulk edit, product editor, spreadsheet, csv import
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Edit thousands of WooCommerce products and variations from one fast, spreadsheet-style screen.

== Description ==

AJSB Woo Bulk Product Editor adds **Products → AJSB Bulk Editor**, a spreadsheet-style screen for managing your whole catalog.

= Product Editor =
* Inline editing of name, SKU, prices, sale dates, stock, dimensions, categories, tags, brand, status, featured, catalog visibility, shipping class, tax, descriptions and images.
* Keyboard-first: Enter saves, Esc cancels, Tab moves to the next cell, arrow keys navigate, Ctrl+Z / Ctrl+Y undo and redo.
* Auto-save each cell, or collect edits and save them together.
* Expand variable products to edit their variations, including attributes.
* Show, hide, reorder and resize columns; preferences are remembered per user.
* Sticky header and product name column; server-side paging and sorting.
* Instant search by name, ID or SKU (including variation SKUs).
* Catalog health counters: missing SKUs, images and descriptions, duplicate SKUs and names, out-of-stock and draft products.

= Filters =
Name, ID, SKU, type, category, tag, brand, regular and sale price ranges, stock status and quantity, product status, featured, with/without sale price, missing image/SKU/description/price/category and duplicates. Save filters privately or share them with every editor.

= Bulk operations =
Set, increase or decrease prices by percentage or fixed amount, set sale price from the regular price, set or adjust stock, stock status and management, add/remove/replace categories, tags and brands, status, featured, catalog visibility, tax, shipping class, weight and dimensions, find-and-replace text and more. Every operation is confirmed with the exact product count, runs in batches, and can be reverted.

= Import and export =
Export all, selected or filtered products (with variations) to CSV with chosen columns. Import CSV files with column mapping, a dry-run preview, validation, matching by ID or SKU, optional creation of new products, progress and a downloadable error report.

= Safe by design =
* All writes go through the WooCommerce product API, so lookup tables, caches and variable product prices stay in sync.
* Nonce and capability checks on every request; per-product edit permission checks; validation on the server.
* Change history with previous and new values; revert single changes or whole operations.
* Two people editing the same product: the second save is stopped and the row reloaded instead of silently overwriting.

== Installation ==

1. Upload the `ajsb-woo-bulk-product-editor` folder to `/wp-content/plugins/`.
2. Activate the plugin. WooCommerce must be active.
3. Open **Products → AJSB Bulk Editor**.
4. Choose which roles may use the editor under **Settings** (administrators always can; shop managers by default).

== Frequently Asked Questions ==

= How do I list several categories in a CSV? =
Separate them with `|`. Use `Parent > Child` for sub-categories, for example `Clothing > Shirts | Sale`.

= What happens to empty CSV cells? =
They leave the current value unchanged, unless you turn on "Empty cells clear the value" when importing.

= Can I undo a bulk operation? =
Yes. Go to **Bulk Actions → Recent operations** (or the History tab) and choose Revert. Products changed again after the operation are left as they are.

= Does it work with large catalogs? =
Yes. Lists are paged on the server, search is debounced, terms and variations load on demand, and bulk work, imports and exports run in batches sized in the settings.

= Where are export files kept? =
In `wp-content/uploads/ajsb-bpe/`, protected from direct access and deleted after download (or after one day).

== Developer notes ==

* REST API: `GET /wp-json/ajsb-bpe/v1/products`, `GET /wp-json/ajsb-bpe/v1/products/{id}/variations`, `POST /wp-json/ajsb-bpe/v1/changes` with `{"changes":[{"id":1,"field":"regular_price","value":"9.99"}]}`.
* Filters: `ajsb_bpe_columns`, `ajsb_bpe_locked_fields`, `ajsb_bpe_bulk_operations`, `ajsb_bpe_brand_taxonomies`, `ajsb_bpe_get_value`; action `ajsb_bpe_set_value` for custom fields.

== Changelog ==

= 1.0.0 =
* First release.
