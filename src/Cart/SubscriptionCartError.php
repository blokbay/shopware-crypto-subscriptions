<?php declare(strict_types=1);

namespace Blokbay\Subscriptions\Cart;

use Shopware\Core\Checkout\Cart\Error\Error;

/** Shown with the storefront snippets "error.<key>" and "checkout.<key>"; blocking only when the order would be placed wrongly. */
class SubscriptionCartError extends Error
{
    public function __construct(private readonly string $key, private readonly bool $blocking)
    {
        parent::__construct();
    }

    public function getId(): string
    {
        return $this->key;
    }

    public function getMessageKey(): string
    {
        return $this->key;
    }

    public function getLevel(): int
    {
        return $this->blocking ? self::LEVEL_ERROR : self::LEVEL_WARNING;
    }

    public function blockOrder(): bool
    {
        return $this->blocking;
    }

    /** Checked again at every calculation of the cart: it disappears as soon as the customer fixes it. */
    public function isPersistent(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function getParameters(): array
    {
        return [];
    }
}
