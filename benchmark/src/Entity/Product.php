<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'product')]
class Product
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(type: 'string', length: 32)]
    public string $sku;

    #[ORM\Column(type: 'string', length: 150)]
    public string $name;

    #[ORM\Column(type: 'text')]
    public string $description;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2)]
    public string $price;

    /** @var resource|string|null */
    #[ORM\Column(type: 'blob', nullable: true)]
    public mixed $thumbnail = null;
}
