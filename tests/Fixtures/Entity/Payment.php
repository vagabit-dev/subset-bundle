<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Fixtures\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'payments')]
class Payment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string')]
    public string $reference;

    #[ORM\ManyToOne(targetEntity: PurchaseOrder::class)]
    #[ORM\JoinColumn(name: 'purchase_order_id', referencedColumnName: 'id', nullable: false)]
    public PurchaseOrder $purchaseOrder;

    /** @var Collection<int, PaymentRefund> */
    #[ORM\OneToMany(mappedBy: 'payment', targetEntity: PaymentRefund::class)]
    public Collection $refunds;

    public function __construct(string $reference, PurchaseOrder $purchaseOrder)
    {
        $this->reference = $reference;
        $this->purchaseOrder = $purchaseOrder;
        $this->refunds = new ArrayCollection();
    }
}