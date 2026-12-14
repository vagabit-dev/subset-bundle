<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'book_items')]
class BookItem extends JoinedItem
{
    #[ORM\Column(type: 'string')]
    public string $isbn;

    public function __construct(string $title, string $isbn)
    {
        parent::__construct($title);
        $this->isbn = $isbn;
    }
}