# What is in the JSON index, and how it stays current

The index has one JSON document per product, in the table `catalog_product_json`, and one more document for each store view
in which the product has values of its own. Lists of products read these documents instead of joining an attribute table
(EAV) for every attribute.

## No changelog: triggers write the document at once

Most Magento indexes that are set to "Update by Schedule" work in two steps. A trigger writes the id of the changed product
in a changelog table (`..._cl`), and cron updates the index later. Until then the index is old.

**This index has no changelog.** The triggers on the five attribute tables write the new values straight into the JSON
document, in the same transaction that saves the product:

| | Index with a changelog | JSON index |
|---|---|---|
| What the trigger writes | The id of the product, in a changelog table | The values, in the document |
| When the index is current | After the next cron run | As soon as the product is saved |
| If saving fails | The change is undone, so nothing is left to do | The document is undone together with the product |
| If cron does not run | The index stays old | Saved products are current all the same |

A trigger runs once for a statement, not once for a value, so a mass action or an import writes each document once per
statement. The other Magento indexers are not changed and keep their changelogs.

The price is that saving itself takes a little longer: 10 ms instead of 5 ms for the price of one product, and 52 ms
instead of 13 ms for 500 products. The [README](../README.md#what-it-costs) has all the numbers.

Cron or a reindex is needed only when the *choice* of attributes changes, or after the index was switched off.

## Which attributes go into the JSON

An attribute is in the documents if at least one of these properties is on in **Stores > Attributes > Product**:

- Used in Product Listing
- Used for Sorting in Product Listing
- Use in Layered Navigation
- Use for Promo Rule Conditions
- Visible on Catalog Pages on Storefront
- Allow HTML Tags on Storefront
- Use in Filter Options (filters of the product grid in the admin)

`name`, `price`, `status` and `visibility` are always there and cannot be left out.

With Magento's sample data these are 56 of 74 attributes.

## Which attributes do not

- **Attributes with none of these properties.**
- **Attributes on the list of exceptions**, whatever their properties. From the start this list has one attribute, the
  long `description`.
- **Fields of the product table itself**, such as the SKU and the dates of creation and change. They are not attribute
  values, and Magento reads them from `catalog_product_entity` without a join.

Nothing is lost: what is not in the document is read from its attribute table, and the page shows the same.

## The description, and how to put it back

`description` is not fixed in the code. It is only the default of a setting, because long texts make the documents large
and few lists need them:

| 124,914 products | Without `description` (default) | With `description` |
|---|---|---|
| Size of the documents | 64 MB | 137 MB |
| Changing prices | | A third slower |

To change the list, open **Stores > Configuration > Catalog > Catalog > Storefront > Keep out of the Flat JSON Index**.
Attributes that are selected stay out. Hold Ctrl (Cmd on a Mac) and click `description` to deselect it. The list may be
empty. Then rebuild the index, or wait for cron:

```bash
bin/magento indexer:reindex catalog_product_json
```

From the command line, give the whole list, separated by commas:

```bash
bin/magento config:set catalog/frontend/product_json_exclude description,short_description
bin/magento cache:flush
bin/magento indexer:reindex catalog_product_json
```

Until the index is built again, lists read the attribute tables, so they are slower for that time but correct.

## When the choice of attributes changes

| What happens | What to do |
|---|---|
| A new attribute is created in the admin | Nothing, it is in the documents from its first value on |
| A property from the list above is switched on or off | Reindex, or wait for cron |
| The list of exceptions is changed | Reindex, or wait for cron |
| An attribute is added by code with `EavSetup` | `setup:upgrade` and reindex |

## Look and check

```bash
bin/magento postgento:flat-index:check
```

It prints the attributes that are in the documents and compares every document with the attribute tables. If something
differs, `bin/magento indexer:reindex catalog_product_json` writes only the documents that need it.
