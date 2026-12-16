<?php

namespace App\Services\Billing;

use App\Models\Setting;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Bank transfer and crypto payment details, and how renewals work.
 * Stored encrypted as one setting and edited on Administrative › Payments › Payment methods.
 */
class ManualPaymentMethods
{
    public const KEY = 'payments.manual';

    public const BANK = 'bank';

    public const CRYPTO = 'crypto';

    public const LABELS = [
        self::BANK => 'Bank transfer',
        self::CRYPTO => 'Cryptocurrency',
    ];

    /** Card renewals: charge the saved card, or the member pays each period. */
    public const RENEW_AUTOMATIC = 'automatic';

    public const RENEW_EACH_PERIOD = 'each_period';

    public const MAX_WALLETS = 10;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array{
     *     bank: array{enabled: bool, account_name: string|null, bank_name: string|null, account_number: string|null, other_details: string|null, instructions: string|null},
     *     crypto: array{enabled: bool, wallets: list<array{asset: string, network: string, address: string}>, instructions: string|null},
     *     card_renewal: string,
     *     expiry_days: int,
     *     grace_days: int
     * }
     */
    public static function defaults(): array
    {
        return [
            'bank' => ['enabled' => false, 'account_name' => null, 'bank_name' => null, 'account_number' => null, 'other_details' => null, 'instructions' => null],
            'crypto' => ['enabled' => false, 'wallets' => [], 'instructions' => null],
            'card_renewal' => self::RENEW_AUTOMATIC,
            'expiry_days' => 7,
            'grace_days' => 3,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $stored = json_decode((string) Setting::getValue(self::KEY, ''), true);

        if (! is_array($stored)) {
            return self::defaults();
        }

        try {
            return $this->clean(array_replace_recursive(self::defaults(), $stored));
        } catch (ValidationException) {
            return self::defaults();
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function save(User $actor, array $input): void
    {
        $data = $this->clean($input);

        $setting = Setting::query()->updateOrCreate(
            ['key' => self::KEY],
            ['value' => json_encode($data, JSON_THROW_ON_ERROR), 'type' => 'json', 'group' => 'paymentGateways'],
        );

        $this->audit->record('billing.payment_methods_updated', $actor, $setting, [
            'bank' => $data['bank']['enabled'],
            'crypto' => $data['crypto']['enabled'],
            'card_renewal' => $data['card_renewal'],
        ]);
    }

    /**
     * Methods members can choose now: switched on and filled in.
     *
     * @return list<string>
     */
    public function available(): array
    {
        $config = $this->get();

        return array_values(array_filter([
            $config['bank']['enabled'] && filled($config['bank']['account_number']) ? self::BANK : null,
            $config['crypto']['enabled'] && $config['crypto']['wallets'] !== [] ? self::CRYPTO : null,
        ]));
    }

    public function chargesEachPeriod(): bool
    {
        return $this->get()['card_renewal'] === self::RENEW_EACH_PERIOD;
    }

    public function expiryDays(): int
    {
        return (int) $this->get()['expiry_days'];
    }

    public function graceDays(): int
    {
        return (int) $this->get()['grace_days'];
    }

    /**
     * What a member is shown for a method, kept with each payment so later
     * edits do not change details already given out.
     *
     * @return array<string, mixed>
     */
    public function instructionsFor(string $method): array
    {
        $config = $this->get();

        return match ($method) {
            self::BANK => [
                'method' => self::BANK,
                'fields' => array_values(array_filter([
                    ['label' => 'Account name', 'value' => $config['bank']['account_name']],
                    ['label' => 'Bank', 'value' => $config['bank']['bank_name']],
                    ['label' => 'Account number', 'value' => $config['bank']['account_number'], 'copy' => true],
                ], fn (array $field) => filled($field['value']))),
                'other_details' => $config['bank']['other_details'],
                'instructions' => $config['bank']['instructions'],
            ],
            self::CRYPTO => [
                'method' => self::CRYPTO,
                'wallets' => $config['crypto']['wallets'],
                'instructions' => $config['crypto']['instructions'],
            ],
            default => throw new \InvalidArgumentException('Unknown payment method.'),
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function clean(array $input): array
    {
        $input['crypto']['wallets'] = array_values(array_filter(
            (array) ($input['crypto']['wallets'] ?? []),
            fn ($wallet) => is_array($wallet) && trim((string) ($wallet['address'] ?? '')) !== '',
        ));

        $data = Validator::make($input, [
            'bank.enabled' => ['boolean'],
            'bank.account_name' => ['nullable', 'string', 'max:120', 'required_if_accepted:bank.enabled'],
            'bank.bank_name' => ['nullable', 'string', 'max:120', 'required_if_accepted:bank.enabled'],
            'bank.account_number' => ['nullable', 'string', 'max:64', 'required_if_accepted:bank.enabled'],
            'bank.other_details' => ['nullable', 'string', 'max:500'],
            'bank.instructions' => ['nullable', 'string', 'max:1000'],
            'crypto.enabled' => ['boolean'],
            'crypto.wallets' => ['array', 'max:'.self::MAX_WALLETS, 'required_if_accepted:crypto.enabled'],
            'crypto.wallets.*.asset' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9.\- ]+$/'],
            'crypto.wallets.*.network' => ['required', 'string', 'max:40'],
            'crypto.wallets.*.address' => ['required', 'string', 'max:140', 'regex:/^[A-Za-z0-9:_\-]+$/'],
            'crypto.instructions' => ['nullable', 'string', 'max:1000'],
            'card_renewal' => ['required', 'in:'.self::RENEW_AUTOMATIC.','.self::RENEW_EACH_PERIOD],
            'expiry_days' => ['required', 'integer', 'min:1', 'max:60'],
            'grace_days' => ['required', 'integer', 'min:0', 'max:30'],
        ], [
            'crypto.wallets.required_if_accepted' => 'Add at least one wallet to accept crypto.',
            'crypto.wallets.*.address.regex' => 'A wallet address can only use letters, numbers, ":", "_" and "-".',
        ])->validate();

        $text = fn (mixed $value): ?string => filled($value) ? trim((string) $value) : null;

        return [
            'bank' => [
                'enabled' => (bool) ($data['bank']['enabled'] ?? false),
                'account_name' => $text($data['bank']['account_name'] ?? null),
                'bank_name' => $text($data['bank']['bank_name'] ?? null),
                'account_number' => $text($data['bank']['account_number'] ?? null),
                'other_details' => $text($data['bank']['other_details'] ?? null),
                'instructions' => $text($data['bank']['instructions'] ?? null),
            ],
            'crypto' => [
                'enabled' => (bool) ($data['crypto']['enabled'] ?? false),
                'wallets' => array_map(fn (array $wallet) => [
                    'asset' => strtoupper(trim($wallet['asset'])),
                    'network' => trim($wallet['network']),
                    'address' => trim($wallet['address']),
                ], $data['crypto']['wallets'] ?? []),
                'instructions' => $text($data['crypto']['instructions'] ?? null),
            ],
            'card_renewal' => $data['card_renewal'],
            'expiry_days' => (int) $data['expiry_days'],
            'grace_days' => (int) $data['grace_days'],
        ];
    }
}
