<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'locale_messages')]
class LocaleMessage
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 10)]
    public string $locale;

    #[ORM\Id]
    #[ORM\Column(name: 'message_key', type: 'string', length: 100)]
    public string $messageKey;

    #[ORM\Column(type: 'text')]
    public string $message;

    public function __construct(string $locale, string $messageKey, string $message)
    {
        $this->locale = $locale;
        $this->messageKey = $messageKey;
        $this->message = $message;
    }
}