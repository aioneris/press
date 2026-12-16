<?php

namespace App\Services\Billing;

use App\Models\Setting;

/**
 * Which payment gateways can take payments right now: switched on in Site
 * Settings and holding real keys (the sample "xxx" keys do not count).
 */
class PaymentGateways
{
    public const STRIPE = 'stripe';

    public const PAYSTACK = 'paystack';

    public const BANK = ManualPaymentMethods::BANK;

    public const CRYPTO = ManualPaymentMethods::CRYPTO;

    public const LABELS = [
        self::STRIPE => 'Card (Stripe)',
        self::PAYSTACK => 'Paystack (card, bank transfer, USSD, mobile money)',
        self::BANK => 'Bank transfer',
        self::CRYPTO => 'Cryptocurrency',
    ];

    public function stripe(): bool
    {
        return Setting::getBooleanValue('payments.stripe.enabled', true)
            && $this->looksReal(config('services.stripe.public'), 'pk')
            && $this->looksReal(config('services.stripe.secret'), 'sk');
    }

    public function paystack(): bool
    {
        return Setting::getBooleanValue('payments.paystack.enabled', false)
            && $this->looksReal(config('services.paystack.public'), 'pk')
            && $this->looksReal(config('services.paystack.secret'), 'sk');
    }

    /**
     * @return list<string>
     */
    public function available(): array
    {
        return array_values(array_filter([
            $this->stripe() ? self::STRIPE : null,
            $this->paystack() ? self::PAYSTACK : null,
        ]));
    }

    public function any(): bool
    {
        return $this->available() !== [];
    }

    /**
     * Methods to offer at checkout, card gateways first.
     *
     * Paying each period (a renewal, or "members pay each period" in
     * Administrative › Payments › Payment methods) leaves out Stripe: its subscriptions always
     * keep the card on file. Paystack then takes a one-off payment.
     *
     * @return list<string>
     */
    public function forCheckout(bool $prepaid = false): array
    {
        $eachPeriod = $prepaid || app(ManualPaymentMethods::class)->chargesEachPeriod();

        return array_values(array_filter([
            ...array_filter($this->available(), fn (string $key) => ! ($eachPeriod && $key === self::STRIPE)),
            ...app(ManualPaymentMethods::class)->available(),
        ]));
    }

    /**
     * The billing currency from Site Settings (every gateway charges in it).
     */
    public function currency(): string
    {
        return strtoupper((string) (Setting::getValue('payments.currency') ?: config('services.stripe.currency') ?: 'USD'));
    }

    private function looksReal(mixed $key, string $prefix): bool
    {
        return is_string($key) && preg_match('/^'.$prefix.'_(test|live)_[A-Za-z0-9]{12,}$/', $key) === 1;
    }
}
