<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'order_lines')]
class OrderLine
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string')]
    public string $description;

    #[ORM\ManyToOne(targetEntity: PurchaseOrder::class)]
    #[ORM\JoinColumn(name: 'purchase_order_id', referencedColumnName: 'id', nullable: false)]
    public PurchaseOrder $purchaseOrder;

    public function __construct(string $description, PurchaseOrder $purchaseOrder)
    {
        $this->description = $description;
        $this->purchaseOrder = $purchaseOrder;
    }
}