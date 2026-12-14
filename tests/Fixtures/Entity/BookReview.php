<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Fixtures\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'book_reviews')]
class BookReview
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public ?int $id = null;

    /** @var Collection<int, BookItem> */
    #[ORM\ManyToMany(targetEntity: BookItem::class)]
    #[ORM\JoinTable(
        name: 'reviewed_books',
        joinColumns: [new ORM\JoinColumn(name: 'review_id', referencedColumnName: 'id')],
        inverseJoinColumns: [new ORM\JoinColumn(name: 'book_id', referencedColumnName: 'id')],
    )]
    public Collection $reviewedBooks;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: BookItem::class)]
        #[ORM\JoinColumn(nullable: false)]
        public BookItem $book,
    ) {
        $this->reviewedBooks = new ArrayCollection();
    }
}