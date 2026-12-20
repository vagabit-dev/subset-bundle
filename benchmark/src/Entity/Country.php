<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'country')]
class Country
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(type: 'string', length: 2)]
    public string $code;

    #[ORM\Column(type: 'string', length: 100)]
    public string $name;
}
