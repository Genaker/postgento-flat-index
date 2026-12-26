<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Test\Integration;

use Genaker\PgFlatIndex\Model\Attributes;
use Genaker\PgFlatIndex\Model\State;
use Genaker\PgFlatIndex\Model\Storage;
use Genaker\PgFlatIndex\Plugin\ReadAttributesFromJson;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\TestFramework\App\Config as TestConfig;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Three products, a valid index, and lists that are read once from the documents and once from the attribute tables
 */
abstract class ProductsTestCase extends TestCase
{
    protected Storage $storage;
    protected AdapterInterface $connection;
    /** @var int[] */
    protected array $ids = [];

    protected function setUp(): void
    {
        $this->storage = $this->get(Storage::class);
        if (!$this->storage->isSupported()) {
            $this->markTestSkipped('Documents of products are kept in Postgres');
        }
        $this->connection = $this->get(ResourceConnection::class)->getConnection();
        $this->get(IndexerRegistry::class)->get(State::INDEXER)->getState()->setStatus('valid')->save();
        $this->storage->rebuild();
        $this->readFromJson();
        foreach (['Red "big" jacket', "It's a \\ blue bag", 'Ünïcode jacket'] as $i => $name) {
            $this->ids[] = $this->create($name, 10.5 + $i * 10, 'key-' . uniqid());
        }
    }

    protected function tearDown(): void
    {
        $this->state()->forget();
    }

    protected function create(string $name, float $price, string $urlKey): int
    {
        $product = Bootstrap::getObjectManager()->create(Product::class)->setData([
            'type_id' => 'simple', 'attribute_set_id' => 4, 'website_ids' => [1], 'sku' => uniqid('json-'),
            'name' => $name, 'price' => $price, 'status' => 1, 'visibility' => 4, 'weight' => 1, 'url_key' => $urlKey,
            'tax_class_id' => 2, 'stock_data' => ['use_config_manage_stock' => 1, 'qty' => 5, 'is_in_stock' => 1],
        ]);
        return (int)$this->get(ProductRepositoryInterface::class)->save($product)->getId();
    }

    protected function readFromJson(bool $json = true): void
    {
        (new \ReflectionProperty(State::class, 'available'))->setValue($this->state(), $json);
        (new \ReflectionProperty(State::class, 'attributes'))
            ->setValue($this->state(), $json ? array_flip($this->get(Attributes::class)->codes()) : []);
        (new \ReflectionProperty(State::class, 'until'))->setValue($this->state(), INF);
    }

    /**
     * The state that the connection asks. When the tests have just installed the shop, the object manager has another one
     */
    protected function state(): State
    {
        $renderer = (new \ReflectionProperty(Select::class, 'selectRenderer'))->getValue($this->connection->select());
        $plugins = (new \ReflectionProperty($renderer, 'pluginList'))->getValue($renderer);
        $plugin = $plugins->getPlugin(SelectRenderer::class, 'genaker_pgflatindex_json');
        return (new \ReflectionProperty(ReadAttributesFromJson::class, 'state'))->getValue($plugin);
    }

    /**
     * The configuration that the state asks, for the same reason
     */
    protected function config(): TestConfig
    {
        return (new \ReflectionProperty(State::class, 'config'))->getValue($this->state());
    }

    protected function products(int $store = 0): Collection
    {
        return Bootstrap::getObjectManager()->create(Collection::class)->setStoreId($store)
            ->addAttributeToFilter('entity_id', ['in' => $this->ids]);
    }

    protected function document(int $id, int $store = 0): ?array
    {
        $document = $this->connection->fetchOne(
            "SELECT doc FROM {$this->storage->table()} WHERE entity_id = $id AND store_id = $store"
        );
        return $document ? json_decode($document, true) : null;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    protected function get(string $class): object
    {
        return Bootstrap::getObjectManager()->get($class);
    }
}
