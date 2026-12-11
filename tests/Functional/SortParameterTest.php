<?php

namespace Prezent\CrudBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Prezent\CrudBundle\Model\Configuration;
use Prezent\CrudBundle\Tests\Fixture\Functional\AppBundle\Controller\ProductController;
use Prezent\CrudBundle\Tests\Fixture\Functional\AppBundle\Grid\RecordingColumnTypeExtension;
use Prezent\CrudBundle\Tests\Fixture\Functional\AppFixtures;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The sort_by and sort_order query parameters end up in the list query's ORDER BY.
 * Only sortable grid columns and ASC/DESC may get there; anything else falls back
 * to the configured default sort.
 */
class SortParameterTest extends WebTestCase
{
    private $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::createDatabase($this->client);
        self::loadFixtures($this->client, new AppFixtures(3));

        ProductController::setConfigurator(null);
        ProductController::$lastOrderBy = [];
        ProductController::$extraSortFields = [];
    }

    public function testNonSortableColumnIsRejected()
    {
        $this->requestIndex(['sort_by' => 'valid', 'sort_order' => 'DESC']);

        $this->assertSame(['o.id DESC'], ProductController::$lastOrderBy);
    }

    public function testExtraSortFieldsViaOverride()
    {
        ProductController::$extraSortFields = ['valid'];

        $this->requestIndex(['sort_by' => 'valid', 'sort_order' => 'DESC']);

        $this->assertSame(['o.valid DESC'], ProductController::$lastOrderBy);
    }

    public function testDefaultSort()
    {
        $this->requestIndex([]);

        $this->assertSame(['o.id ASC'], ProductController::$lastOrderBy);
    }

    public function testSortableColumn()
    {
        $this->requestIndex(['sort_by' => 'name', 'sort_order' => 'DESC']);

        $this->assertSame(['o.name DESC'], ProductController::$lastOrderBy);
    }

    public function testSortOrderIsCaseInsensitive()
    {
        $this->requestIndex(['sort_by' => 'name', 'sort_order' => 'desc']);

        $this->assertSame(['o.name DESC'], ProductController::$lastOrderBy);
    }

    /**
     * @dataProvider invalidSortFieldProvider
     */
    #[DataProvider('invalidSortFieldProvider')]
    public function testInvalidSortFieldFallsBackToDefault(string $sortBy)
    {
        $crawler = $this->requestIndex(['sort_by' => $sortBy, 'sort_order' => 'DESC']);

        $this->assertSame(['o.id DESC'], ProductController::$lastOrderBy);

        // The rejected value must not be carried over into the sort links
        $links = $crawler->filter('a.prezent-grid-sortable')->each(fn ($link) => $link->attr('href'));
        $this->assertNotEmpty($links);

        foreach ($links as $href) {
            parse_str((string) parse_url($href, PHP_URL_QUERY), $params);
            $this->assertContains($params['sort_by'] ?? null, ['id', 'name'], $href);
        }
    }

    public static function invalidSortFieldProvider()
    {
        return [
            'entity field that is not a grid column' => ['valid'],
            'aliased entity field that is not a grid column' => ['o.valid'],
            'field of another alias' => ['u.password'],
            'underscore-prefixed alias' => ['_secret'],
            'conditional expression' => ["CASE WHEN o.name = 'product-1' THEN 0 ELSE 1 END"],
            'subquery' => ['(SELECT MAX(p.id) FROM ' . 'Prezent\CrudBundle\Tests\Fixture\Functional\AppBundle\Entity\Product p)'],
            'column plus injected order' => ['name, o.valid'],
            'empty string' => [''],
        ];
    }

    /**
     * @dataProvider invalidSortOrderProvider
     */
    #[DataProvider('invalidSortOrderProvider')]
    public function testInvalidSortOrderFallsBackToDefault(string $sortOrder)
    {
        $this->requestIndex(['sort_by' => 'name', 'sort_order' => $sortOrder]);

        $this->assertSame(['o.name ASC'], ProductController::$lastOrderBy);
    }

    public static function invalidSortOrderProvider()
    {
        return [
            'extra order expression' => ['ASC, o.valid'],
            'subquery' => ['DESC, (SELECT 1)'],
            'nulls clause' => ['DESC NULLS FIRST'],
            'padded direction' => [' DESC'],
            'empty string' => [''],
        ];
    }

    public function testArrayParametersFallBackToDefault()
    {
        $this->client->request('GET', '/product/?sort_by[]=name&sort_order[]=DESC');

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertSame(['o.id ASC'], ProductController::$lastOrderBy);
    }

    public function testArraySortOrderWithValidField()
    {
        $this->client->request('GET', '/product/?sort_by=name&sort_order[]=DESC');

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertSame(['o.name ASC'], ProductController::$lastOrderBy);
    }

    public function testGridViewNeverSeesRawSortInput()
    {
        RecordingColumnTypeExtension::$seen = [];
        $payload = "CASE WHEN o.name = 'product-1' THEN 0 ELSE 1 END";

        $this->requestIndex(['sort_by' => $payload, 'sort_order' => 'ASC, o.valid']);
        $this->requestIndex(['sort_by' => 'name', 'sort_order' => 'DESC, (SELECT 1)']);
        $this->client->request('GET', '/product/sorted/' . rawurlencode($payload) . '/DESC');

        $this->assertNotEmpty(RecordingColumnTypeExtension::$seen);

        foreach (RecordingColumnTypeExtension::$seen as $value) {
            $this->assertContains($value, ['id', 'name', 'ASC', 'DESC']);
        }
    }

    public function testRouteAttributes()
    {
        $this->client->request('GET', '/product/sorted/name/DESC');
        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertSame(['o.name DESC'], ProductController::$lastOrderBy);

        $this->client->request('GET', '/product/sorted/valid/DESC');
        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertSame(['o.id DESC'], ProductController::$lastOrderBy);

        $this->client->request('GET', '/product/sorted/name/' . rawurlencode('ASC, o.valid'));
        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertSame(['o.name ASC'], ProductController::$lastOrderBy);
    }

    public function testRouteAttributesTakePrecedenceOverQuery()
    {
        $this->client->request('GET', '/product/sorted/name/DESC?sort_by=valid&sort_order=ASC');

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertSame(['o.name DESC'], ProductController::$lastOrderBy);
    }

    public function testConfiguredDefaultSortFieldIsAllowed()
    {
        ProductController::setConfigurator(function (Configuration $config) {
            $config->setDefaultSortField('valid')->setDefaultSortOrder('desc');
        });

        $this->requestIndex([]);
        $this->assertSame(['o.valid DESC'], ProductController::$lastOrderBy);

        $this->requestIndex(['sort_by' => 'valid', 'sort_order' => 'ASC']);
        $this->assertSame(['o.valid ASC'], ProductController::$lastOrderBy);
    }

    public function testInvalidConfiguredSortOrderFallsBackToAscending()
    {
        ProductController::setConfigurator(function (Configuration $config) {
            $config->setDefaultSortOrder('sideways');
        });

        $this->requestIndex([]);

        $this->assertSame(['o.id ASC'], ProductController::$lastOrderBy);
    }

    public function testColumnSortFieldOption()
    {
        ProductController::setConfigurator(function (Configuration $config) {
            $config->setGridOptions(['name_sort_field' => 'o.name']);
        });

        $this->requestIndex(['sort_by' => 'o.name', 'sort_order' => 'DESC']);
        $this->assertSame(['o.name DESC'], ProductController::$lastOrderBy);

        // The column name itself is not what the grid links to, so it is not allowed
        $this->requestIndex(['sort_by' => 'name', 'sort_order' => 'DESC']);
        $this->assertSame(['o.id DESC'], ProductController::$lastOrderBy);
    }

    public function testSortLinksStillWork()
    {
        $crawler = $this->client->request('GET', '/product/');
        $crawler = $this->client->click($crawler->selectLink('name')->link());

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertSame(['o.name ASC'], ProductController::$lastOrderBy);

        $this->client->click($crawler->selectLink('name')->link());

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertSame(['o.name DESC'], ProductController::$lastOrderBy);
    }

    private function requestIndex(array $query): Crawler
    {
        $crawler = $this->client->request('GET', '/product/', $query);

        $this->assertTrue(
            $this->client->getResponse()->isSuccessful(),
            sprintf('GET /product/ with %s returned %d', json_encode($query), $this->client->getResponse()->getStatusCode())
        );

        return $crawler;
    }
}
