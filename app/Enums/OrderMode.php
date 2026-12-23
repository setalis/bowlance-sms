<?php

namespace App\Enums;

enum OrderMode: string
{
    case Onsite = 'onsite';
    case Delivery = 'delivery';

    public const SESSION_KEY = 'order_mode';

    public static function current(): ?self
    {
        $value = session(self::SESSION_KEY);

        return is_string($value) ? self::tryFrom($value) : null;
    }

    public static function put(self $mode): void
    {
        session([self::SESSION_KEY => $mode->value]);
    }

    public static function fromDeliveryType(DeliveryType $deliveryType): self
    {
        return $deliveryType === DeliveryType::Delivery
            ? self::Delivery
            : self::Onsite;
    }

    public static function resolveForCheckout(?DeliveryType $deliveryType): ?self
    {
        $mode = self::current();

        if ($mode !== null || $deliveryType === null) {
            return $mode;
        }

        return self::fromDeliveryType($deliveryType);
    }

    public static function restoreFromDeliveryType(?DeliveryType $deliveryType): ?self
    {
        $mode = self::resolveForCheckout($deliveryType);

        if ($mode !== null && self::current() === null) {
            self::put($mode);
        }

        return $mode;
    }

    public function allows(DeliveryType $deliveryType): bool
    {
        return match ($this) {
            self::Onsite => $deliveryType === DeliveryType::Pickup || $deliveryType === DeliveryType::DineIn,
            self::Delivery => $deliveryType === DeliveryType::Delivery,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Onsite => __('frontend.order_mode_onsite'),
            self::Delivery => __('frontend.order_mode_delivery'),
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::Onsite => __('frontend.order_mode_onsite_short'),
            self::Delivery => __('frontend.order_mode_delivery_short'),
        };
    }
}
