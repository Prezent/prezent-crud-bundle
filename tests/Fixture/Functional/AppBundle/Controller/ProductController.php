<?php

namespace Prezent\CrudBundle\Tests\Fixture\Functional\AppBundle\Controller;

use Doctrine\ORM\QueryBuilder;
use Prezent\CrudBundle\Controller\CrudController;
use Prezent\CrudBundle\Model\Configuration;
use Prezent\CrudBundle\Tests\Fixture\Functional\AppBundle\Entity\Product;
use Prezent\CrudBundle\Tests\Fixture\Functional\AppBundle\Form\ProductForm;
use Prezent\CrudBundle\Tests\Fixture\Functional\AppBundle\Grid\ProductGrid;
use Prezent\Grid\Grid;
use Prezent\Grid\GridFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

/**
 * @author Sander Marechal
 */
class ProductController extends CrudController
{
    private static $configurator;

    /**
     * ORDER BY parts of the last list query, for assertions in tests
     */
    public static array $lastOrderBy = [];

    /**
     * Sort fields to allow on top of the grid's sortable columns
     */
    public static array $extraSortFields = [];

    protected function getSortFields(Grid $grid): array
    {
        return array_merge(parent::getSortFields($grid), self::$extraSortFields);
    }

    /**
     * {@inheritDoc}
     */
    protected function configure(Request $request, Configuration $config)
    {
        $config
            ->setEntityClass(Product::class)
            ->setFormType(ProductForm::class)
            ->setGridType(ProductGrid::class)
        ;

        if (self::$configurator) {
            $configurator = self::$configurator;
            $configurator($config);
        }
    }

    /**
     * Index with the sort parameters as route attributes instead of query parameters
     *
     * @Route("/sorted/{sort_by}/{sort_order}")
     */
    public function sortedIndexAction(Request $request, GridFactory $gridFactory): Response
    {
        return $this->indexAction($request, $gridFactory);
    }

    protected function configureListCriteria(Request $request, QueryBuilder $queryBuilder): void
    {
        self::$lastOrderBy = array_map('strval', $queryBuilder->getDQLPart('orderBy'));
    }

    public static function setConfigurator($configurator)
    {
        self::$configurator = $configurator;
    }
}
