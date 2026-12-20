<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Embeddable]
class PostalAddress
{
    #[ORM\Column(type: 'string')]
    public string $street;

    #[ORM\Column(type: 'string')]
    public string $postalCode;
}