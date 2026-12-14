<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'items')]
#[ORM\InheritanceType('JOINED')]
#[ORM\DiscriminatorColumn(name: 'item_type', type: 'string')]
#[ORM\DiscriminatorMap(['item' => JoinedItem::class, 'book' => BookItem::class, 'ebook' => EBookItem::class])]
class JoinedItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    protected ?int $id = null;

    #[ORM\Column(type: 'string')]
    public string $title;

    public function __construct(string $title)
    {
        $this->title = $title;
    }
}