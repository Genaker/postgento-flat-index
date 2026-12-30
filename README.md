# PostGento JSON index (`Genaker_PgFlatIndex`)

Part of [PostGento](https://github.com/Genaker/postgento), Magento on PostgreSQL. Optional.

Magento keeps every attribute value of a product in a row of its own (EAV), so a list of products that is filtered by
price and color and sorted by name joins an attribute table three times, or six times in a store view. This module keeps
the attributes that lists need in one JSON document per product, and lists of products read that document: to filter and
sort, and to get the values they show.

It takes the idea of Magento's Flat Catalog and leaves out its limits:

| | Flat Catalog of Magento | This module |
|---|---|---|
| Attributes | Chosen by their properties in the admin | The same choice, and the filters of the product grid |
| Where it is used | Storefront | Admin and storefront |
| Products that are switched off | Not included | Included |
| After a product is saved | Waits for the indexer | Current at once, in the same transaction |
| New attribute | The table is built again | It is there at once |

The attribute tables stay the place where Magento keeps its values, and indexers go on reading them. The module writes
nothing of its own there and changes no core file: switch it off, and lists read the attribute tables again.

There is no changelog and no wait for cron: triggers write the values straight into the JSON document when a product is
saved. [What is in the JSON index, and how it stays current](docs/JSON-INDEX.md) has the details.

## Speed

124,914 products, PostgreSQL 18, one page of a list. The products and their order are the same in both columns.

| List | Attribute tables | JSON index |
|---|---|---|
| Admin, sorted by name | 101 ms | 2.2 ms |
| Admin, sorted by price | 71 ms | 2.2 ms |
| Admin, part of the name | 46 ms | 2.4 ms |
| Admin, price + color + status, sorted by name | 211 ms | 3.1 ms |
| Admin, URL key is exactly ... | 23 ms | 1.9 ms |
| Storefront collection, sorted by name | 540 to 580 ms | 220 to 350 ms |
| Storefront collection, price range, sorted by price | 141 ms | 78 ms |

Once the products of a list are known, Magento loads their values. This is the time of a whole collection with the
attributes of a catalog page, PHP included, and the values are the same in both columns:

| Products in the list | Attribute tables | JSON index |
|---|---|---|
| 12 | 1.7 ms | 0.7 ms |
| 36 | 2.8 ms | 1.0 ms |
| 200 | 21.7 ms | 4.8 ms |

### What it costs

- **Space:** 62 MB for the documents and 40 MB for their indexes, for those 124,914 products.
- **Writing:** the document is written while the product is saved, so saving takes longer, and nothing is left for later.
  There is no changelog for this index. All the work together is less than with one:

  | Price changed | No index | Changelog, then the index by cron | This module |
  |---|---|---|---|
  | 1 product | 5 ms | 6 + 6 ms | 10 ms |
  | 500 products | 13 ms | 22 + 46 ms | 52 ms |
  | 5,000 products | 90 ms | 135 + 360 ms | 362 ms |

  Magento's own import spends most of its time in PHP, and the documents add little to it. It saves 100 products at a
  time, and a trigger runs once for a statement, not once for a value. The median of three imports of 1,500 products:

  | Import | No index | Changelog, then the index by cron | This module |
  |---|---|---|---|
  | New products | 6.3 s | 6.0 + 0.2 s | 6.5 s |
  | All fields changed | 13.0 s | 13.2 + 0.2 s | 13.2 s |
  | Only the price changed | 10.3 s | 10.2 + 0.2 s | 10.3 s |
  | Nothing changed | 12.8 s | 12.7 + 0.2 s | 12.9 s |

  A program that writes to the attribute tables itself, without Magento, spends its time in the database, and there the
  first table is what to expect. Other indexers keep their changelogs.

### Where it does not help

- Counting the products of a filter "is not" or "is empty" takes longer than from the attribute tables: 93 ms instead of
  41 ms, and 65 ms instead of 49 ms.
- Sorting by an attribute other than the name and the price reads the attribute tables, as without the module.
- The search box above the product grid looks for words in the attribute tables, as without the module. The filters of the
  grid read the documents.
- A part of a text other than the name has no index: all documents are read. For an attribute that few products have, that
  takes longer than its table: 79 ms instead of 27 ms for a part of the meta title.
- A storefront collection of the whole catalog sorted by the price index takes 270 to 680 ms, and 390 to 500 ms from the
  attribute tables: nearly all products are read either way, and the time depends on how many processes PostgreSQL uses.
- Category pages and search get their products from the search engine. The values of those products come from the documents,
  which is one or a few of the hundreds of queries of such a page, so the page as a whole is hardly faster.
- A list that asks for every attribute (`*`) gets most values from the documents and the rest from the attribute tables,
  and takes as long as without the module.

## Installation

In a shop on PostGento:

```bash
bin/magento maintenance:enable
composer require genaker/postgento-flat-index
bin/magento module:enable Genaker_PgFlatIndex
rm -rf generated/code generated/metadata
bin/magento cache:flush
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
bin/magento maintenance:disable
bin/magento indexer:reindex catalog_product_json
```

The same steps, from `rm` on, follow every update of the module. Do not leave out the cleaning, and remove the generated
classes first: they and the cache keep the old code, and every command, `cache:flush` too, can fail with "class does not
exist" or "too few arguments". Restart PHP-FPM as
well if OPcache does not look for changed files (`opcache.validate_timestamps=0`).

The first build takes about 12 seconds for 124,914 products. Until it is done, lists read the attribute tables.

The `pg_trgm` extension makes "part of the name" fast. It comes with PostgreSQL, and the module adds it if the database
user may do so. Otherwise add it as a superuser and run `setup:upgrade` again:

```sql
CREATE EXTENSION pg_trgm;
```

## Which attributes are in the documents

You choose them in **Stores > Attributes > Product**, with the properties that Magento's own flat catalog uses. An attribute
is in the documents when one of these is on:

- Used in Product Listing
- Used for Sorting in Product Listing
- Use in Layered Navigation
- Use for Promo Rule Conditions
- Visible on Catalog Pages on Storefront
- Allow HTML Tags on Storefront
- Use in Filter Options, which adds it to the filters of the product grid in the admin

The name, the price, the status and the visibility are always there. In a shop with Magento's sample data these are 56 of 74
attributes.

**To leave attributes out** and save space, choose them in **Stores > Configuration > Catalog > Catalog > Storefront > Keep
out of the Flat JSON Index**. The long description is on that list from the start, and you can take it off.
[What is in the JSON index](docs/JSON-INDEX.md) explains the choice, the description and what needs a reindex.

`bin/magento postgento:flat-index:check` prints the attributes that are in the documents.

### One index for all of them

One GIN index has the values of all chosen attributes, so each of them can be filtered by an exact value. PostgreSQL
collects new values in a list and puts them into that index later, many at once; a search looks in both, so it always finds
what was just saved. An index for each attribute would only help to sort by it, and every save would write to all of them:

| Price changed | One index for all | An index for each of the 56 |
|---|---|---|
| 1 product | 1.6 ms | 5.5 ms |
| 500 products | 49 ms | 446 ms |
| 5,000 products | 373 ms | 2,590 ms |
| Space for the indexes | 60 MB | 585 MB |

## Settings and commands

| What | Where |
|---|---|
| Switch the index off or on | **Stores > Configuration > Catalog > Catalog > Storefront > Use Flat JSON Index for Products**, or `bin/magento config:set catalog/frontend/product_json 0` |
| Leave attributes out | **Keep out of the Flat JSON Index**, in the same place. Run `indexer:reindex catalog_product_json` after a change, or wait for cron |
| Keep the options for filters | **Index the Options for Filters**, in the same place, or `bin/magento config:set catalog/frontend/product_json_filters 1`. Off by default. Run `indexer:reindex catalog_product_json` after switching it on |
| Large imports | **Update the Options for Filters by Cron**, or `bin/magento config:set catalog/frontend/product_json_filters_by_cron 1`, and 0 afterwards. The save only notes the product, and cron writes the options once a minute |
| Show the attributes, and compare all documents with the attribute tables | `bin/magento postgento:flat-index:check` |
| Repair them | `bin/magento indexer:reindex catalog_product_json`: writes only the documents that differ |
| Remove the module with its table and triggers | `bin/magento module:uninstall --remove-data Genaker_PgFlatIndex` |

| Setting | Lists read | Triggers | Saving a product |
|---|---|---|---|
| Enabled (default) | The documents, once the index is valid | Yes | Writes the document too |
| Disabled | The attribute tables | Removed | As without the module |

After it is enabled again the index is invalid, because products may have changed meanwhile. Lists read the attribute
tables until cron or `indexer:reindex` has checked the documents. If the setting is locked in `app/etc/env.php` or
`config.php`, run `bin/magento setup:upgrade` after a change of it.

Before the code of the module is deleted by hand, switch the index off, then run `module:disable`. Otherwise the triggers
stay in the database.

## How it works

- **Table** `catalog_product_json`: one row for a product and one more for each store view in which it has values of its
  own. `name`, `price`, `status` and `visibility` are columns too, computed by the database from the document.
- **Table** `catalog_product_json_attribute`: the attributes that are in the documents. The triggers and the lists follow it.
- **Table** `catalog_product_json_filter`, only with the setting **Index the Options for Filters**: one short row for a product
  with the options that layered navigation counts, `{"color": [49, 50], "size": [166, 167]}`. A configurable product has those
  of its enabled variants too, and their IDs in the column `variants`. A variant that no list shows has no row. Seven more
  triggers keep it current. Magento does not read it; it is for a storefront that
  counts filters in the database, such as [Laragento](https://github.com/Genaker/laragento). See
  [the options for filters](docs/JSON-INDEX.md#the-options-for-filters).
- **Triggers** on the five attribute tables write the document in the transaction that saves the product. They run once
  for a statement, not for each row, so a mass action writes a document once. There is no changelog, and nothing waits for
  cron after a product is saved.
  If any of the 17 triggers is missing, lists read the attribute tables, until `setup:upgrade` or `indexer:reindex
  catalog_product_json` has made it again and checked the documents.
- **Indexes:** one for the values of all attributes (`attribute = value` and lists of values), one each for the order by
  name and by price, and one for parts of the name.
- **Reading:** when Magento turns a product collection into SQL, the joins of attribute tables become one join of the
  document. A select that needs anything else from those tables is left as it is. When Magento then loads the values of the
  products, one query gets their documents, and only attributes that are not in them are read from the attribute tables. If
  a product of the list has no document, all values of that list come from the attribute tables.

## Tests

```bash
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist vendor/genaker/postgento-flat-index/Test/Unit
```

The integration tests read the same list with the index and without it, and expect the same products in the same order: for
every type of attribute, every condition and sort order, in the admin and in a store, before and after products change and
after a reindex. They compare the loaded values too, those of store views included. They also compare the documents with the attribute tables after Magento saves, changes in bulk and deletes
products, and switch the index off and on. They run on GitHub after every change.

## License

[Apache 2.0](LICENSE)
