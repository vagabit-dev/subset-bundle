<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class DigitalItem extends SingleTableItem
{
    #[ORM\Column(type: 'string', nullable: true)]
    public ?string $downloadUrl = null;
}