<?php

namespace Prezent\CrudBundle\Tests\Fixture\Functional\AppBundle\Grid;

use Prezent\Grid\BaseElementTypeExtension;
use Prezent\Grid\ElementView;
use Prezent\Grid\Extension\Core\Type\ColumnType;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Records the sort parameters that column views see while they are built, for assertions in tests
 */
class RecordingColumnTypeExtension extends BaseElementTypeExtension
{
    public static array $seen = [];

    private $requestStack;

    public function __construct(RequestStack $requestStack)
    {
        $this->requestStack = $requestStack;
    }

    public function buildView(ElementView $view, array $options): void
    {
        if (!$request = $this->requestStack->getCurrentRequest()) {
            return;
        }

        foreach (['sort_by', 'sort_order'] as $parameter) {
            foreach ([$request->attributes->all(), $request->query->all()] as $bag) {
                if (isset($bag[$parameter])) {
                    self::$seen[] = $bag[$parameter];
                }
            }
        }
    }

    public function getExtendedType(): string
    {
        return ColumnType::class;
    }
}
