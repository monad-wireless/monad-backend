<?php

declare(strict_types=1);

namespace App\Quest\Schema;

use App\Enum\QuestStepType;

/**
 * A voluntary step: the phone joins a fleet access point and streams paced UDP to it (2026-12-03).
 *
 * Built for the open-day option O1. monad02 runs a csid access point (`monad-link`, ch149) and
 * records CSI of every frame a station sends. The phone joins, waits for a clock exchange with
 * `collectord` on the access point to come back, then sends MNDP data datagrams at `rate_hz` until
 * the quest ends. The player may skip the step, and the quest never depends on it.
 *
 * **The credential is in the step config, on purpose.** `connect_to_ap` reads SSID and key from
 * the lab bundle because step config is served to every authenticated caller. The researcher
 * decided on 2026-12-03 to ship the passphrase in this quest anyway: the network has no uplink,
 * and the lab bundle is served to the same callers, so moving it there would not hide it. A
 * stranger can join a lab network with nothing behind it. That is the accepted exposure.
 *
 * `collector_host` must be a literal IPv4 address, for the same reason as the bundle's
 * `collector.host`: the network has no DNS.
 */
final class JoinLabNetworkSchema extends AbstractStepSchema
{
    public const RATE_MAX_HZ = 200;
    public const PAYLOAD_MAX_BYTES = 1400;

    public function type(): QuestStepType
    {
        return QuestStepType::JOIN_LAB_NETWORK;
    }

    public function fields(): array
    {
        return [
            $this->descriptionField(),
            new FieldSpec('ssid', FieldSpec::KIND_STRING, true, help: 'The access point SSID, e.g. monad-link.'),
            new FieldSpec('passphrase', FieldSpec::KIND_STRING, true, help: 'WPA2 passphrase, 8 to 63 characters. Every player can read it.'),
            new FieldSpec('collector_host', FieldSpec::KIND_STRING, true, help: 'Literal IPv4 of collectord on the access point, e.g. 10.149.0.1.'),
            new FieldSpec('collector_port', FieldSpec::KIND_INT, false, 1, 65535, help: 'collectord UDP port. Default 9998.'),
            new FieldSpec('rate_hz', FieldSpec::KIND_INT, false, 1, self::RATE_MAX_HZ, help: 'Datagrams per second. Default 50.'),
            new FieldSpec('payload_bytes', FieldSpec::KIND_INT, false, 0, self::PAYLOAD_MAX_BYTES, help: 'Padding after the 48-byte MNDP header. Default 200.'),
            new FieldSpec('offline_leave_seconds', FieldSpec::KIND_INT, false, 5, 600, help: 'Leave the network when the quest server is unreachable this long after a join. Default 20.'),
        ];
    }

    public function validate(array $config): array
    {
        $out = [];
        $this->optionalDescription($config, $out);
        $this->requireString($config, 'ssid', $out);

        if ($this->requireString($config, 'passphrase', $out)) {
            $length = strlen($config['passphrase']);
            if ($length < 8 || $length > 63) {
                $this->invalid('passphrase', 'must be 8 to 63 characters (WPA2)', $out);
            }
        }

        if ($this->requireString($config, 'collector_host', $out)
            && filter_var($config['collector_host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            $this->invalid('collector_host', 'must be a literal IPv4 address (the network has no DNS)', $out);
        }

        $this->bounded($config, 'collector_port', 1, 65535, $out);
        $this->bounded($config, 'rate_hz', 1, self::RATE_MAX_HZ, $out);
        $this->bounded($config, 'payload_bytes', 0, self::PAYLOAD_MAX_BYTES, $out);
        $this->bounded($config, 'offline_leave_seconds', 5, 600, $out);

        foreach (['ap_id', 'password'] as $foreign) {
            if (array_key_exists($foreign, $config)) {
                $this->invalid($foreign, 'belongs to connect_to_ap; this step reads ssid and passphrase', $out);
            }
        }

        return $out;
    }

    public function palette(): array
    {
        return [
            'title' => 'Join the lab network',
            'summary' => 'Voluntary: the phone joins a fleet access point and streams paced UDP to its collector while later steps run. The player can skip it.',
            'disabled_reason' => null,
        ];
    }

    /**
     * Optional integer within [min, max].
     *
     * @param array<string, mixed> $config
     * @param list<string> $out
     */
    private function bounded(array $config, string $field, int $min, int $max, array &$out): void
    {
        if (!array_key_exists($field, $config) || !$this->checkInteger($config, $field, $out)) {
            return;
        }
        if ($config[$field] < $min || $config[$field] > $max) {
            $this->invalid($field, sprintf('must be between %d and %d', $min, $max), $out);
        }
    }
}
