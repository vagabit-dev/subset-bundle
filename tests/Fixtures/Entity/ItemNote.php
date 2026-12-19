<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'item_notes')]
class ItemNote
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: JoinedItem::class)]
    #[ORM\JoinColumn(nullable: false)]
    public JoinedItem $item;

    public function __construct(public string $note, JoinedItem $item)
    {
        $this->item = $item;
    }
}