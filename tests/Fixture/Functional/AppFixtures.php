<?php

namespace Prezent\CrudBundle\Tests\Fixture\Functional;

use Doctrine\Common\DataFixtures\AbstractFixture;
use Doctrine\Persistence\ObjectManager;
use Prezent\CrudBundle\Tests\Fixture\Functional\AppBundle\Entity\Product;

/**
 * @author Sander Marechal
 */
class AppFixtures extends AbstractFixture
{
    public function __construct(private readonly int $num)
    {
    }

    public function load(ObjectManager $om): void
    {
        for ($i = 1; $i <= $this->num; $i++) {
            $product = new Product();
            $product->setName('product-' . $i);

            $om->persist($product);
        }

        $om->flush();
    }
}
