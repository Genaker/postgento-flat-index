# PostGento flat index (`Genaker_PgFlatIndex`)

Part of [PostGento](https://github.com/Genaker/postgento), Magento on PostgreSQL. Optional.

Magento keeps every attribute value of a product in a row of its own (EAV), so a list of products that is filtered by
price and color and sorted by name joins an attribute table three times, or six times in a store view. This module keeps
all attributes of a product in one JSON document, and lists of products read that document.

It takes the idea of Magento's Flat Catalog and leaves out its limits:

| | Flat Catalog of Magento | This module |
|---|---|---|
| Attributes | Those used in product listing | All of them, new ones too |
| Where it is used | Storefront | Admin and storefront |
| Products that are switched off | Not included | Included |
| After a product is saved | Waits for the indexer | Current at once, in the same transaction |
| New attribute | The table is built again | Nothing to do |

The attribute tables stay the place where Magento keeps its values, and indexers go on reading them. The module writes
nothing of its own there and changes no core file: switch it off, and lists read the attribute tables again.

## Speed

124,914 products, PostgreSQL 18, one page of a list. The products and their order are the same in both columns.

| List | Attribute tables | Flat index |
|---|---|---|
| Admin, sorted by name | 101 ms | 2.2 ms |
| Admin, sorted by price | 71 ms | 2.2 ms |
| Admin, part of the name | 46 ms | 2.4 ms |
| Admin, price + color + status, sorted by name | 211 ms | 3.1 ms |
| Admin, URL key is exactly ... | 23 ms | 1.9 ms |
| Storefront collection, sorted by name | 540 to 580 ms | 220 to 350 ms |
| Storefront collection, price range, sorted by price | 141 ms | 78 ms |

### What it costs

- **Space:** 150 MB for the documents and about 60 MB for their indexes, for those 124,914 products.
- **Writing:** the document is written while the product is saved, so saving takes longer, and nothing is left for later.
  There is no changelog for this index. All the work together is less than with one:

  | Price changed | No index | Changelog, then the index by cron | This module |
  |---|---|---|---|
  | 1 product | 5 ms | 6 + 6 ms | 11 ms |
  | 500 products | 13 ms | 17 + 51 ms | 60 ms |
  | 5,000 products | 98 ms | 146 + 517 ms | 428 ms |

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
- A storefront collection of the whole catalog sorted by the price index takes 270 to 680 ms, and 390 to 500 ms from the
  attribute tables: nearly all products are read either way, and the time depends on how many processes PostgreSQL uses.
- Category pages and search get their products from the search engine, and few of their queries change.

## Installation

In a shop on PostGento:

```bash
bin/magento maintenance:enable
composer require genaker/postgento-flat-index
bin/magento module:enable Genaker_PgFlatIndex
bin/magento cache:flush
rm -rf generated/code generated/metadata
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
bin/magento maintenance:disable
bin/magento indexer:reindex catalog_product_json
```

The same steps, from `cache:flush` on, follow every update of the module. Do not leave out the cleaning: the cache and the
generated classes keep the names of the old code, and commands then fail with "class does not exist". Restart PHP-FPM as
well if OPcache does not look for changed files (`opcache.validate_timestamps=0`).

The first build takes about 15 seconds for 124,914 products. Until it is done, lists read the attribute tables.

The `pg_trgm` extension makes "part of the name" fast. It comes with PostgreSQL, and the module adds it if the database
user may do so. Otherwise add it as a superuser and run `setup:upgrade` again:

```sql
CREATE EXTENSION pg_trgm;
```

## Settings and commands

| What | Where |
|---|---|
| Switch the index off or on | **Stores > Configuration > Catalog > Catalog > Storefront > Use Flat JSON Index for Products**, or `bin/magento config:set catalog/frontend/product_json 0` |
| Compare all documents with the attribute tables | `bin/magento postgento:flat-index:check` |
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
- **Triggers** on the five attribute tables write the document in the transaction that saves the product. They run once
  for a statement, not for each row, so a mass action writes a document once.
- **Indexes:** one for the values of all attributes (`attribute = value` and lists of values), one each for the order by
  name and by price, and one for parts of the name.
- **Reading:** when Magento turns a product collection into SQL, the joins of attribute tables become one join of the
  document. A select that needs anything else from those tables is left as it is.

## Tests

```bash
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist vendor/genaker/postgento-flat-index/Test/Unit
```

The integration tests read the same list with the index and without it, and expect the same products in the same order: for
every type of attribute, every condition and sort order, in the admin and in a store, before and after products change and
after a reindex. They also compare the documents with the attribute tables after Magento saves, changes in bulk and deletes
products, and switch the index off and on. They run on GitHub after every change.

## License

[Apache 2.0](LICENSE)
