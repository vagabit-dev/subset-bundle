<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'payment_refunds')]
class PaymentRefund
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string')]
    public string $reference;

    #[ORM\ManyToOne(targetEntity: Payment::class, inversedBy: 'refunds')]
    #[ORM\JoinColumn(name: 'payment_id', referencedColumnName: 'id', nullable: false)]
    public Payment $payment;

    public function __construct(string $reference, Payment $payment)
    {
        $this->reference = $reference;
        $this->payment = $payment;
        $payment->refunds->add($this);
    }
}