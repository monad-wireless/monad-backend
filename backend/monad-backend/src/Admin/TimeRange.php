<?php

namespace App\Admin;

use Symfony\Component\HttpFoundation\Request;

/**
 * The console's one time range (2026-12-11): every list and chart that is about "when" reads it
 * from the same query parameters, so one picker in the top bar filters every page.
 *
 *   ?range=today|24h|7d|30d|90d|all       relative, re-evaluated on every request (the console polls)
 *   ?from=2026-12-01&to=2026-12-08        fixed; dates or date-times in MONAD_ADMIN_TIMEZONE
 *
 * HALF-OPEN: [from, to). `to` as a date means the start of that day, so from=12-01&to=12-08 is
 * seven whole days. Stored timestamps are UTC (`timestamp without time zone`, the PHP default zone
 * of the container), so the bounds leave here in UTC. A missing or unreadable value is 7 days.
 */
final class TimeRange
{
    public const PRESETS = ['today', '24h', '7d', '30d', '90d', 'all'];
    public const DEFAULT = '7d';

    private function __construct(
        public readonly ?\DateTimeImmutable $from,
        public readonly ?\DateTimeImmutable $to,
        public readonly string $key,
        public readonly string $label,
        public readonly bool $relative,
    ) {
    }

    public static function fromRequest(Request $request, string $timezone, ?\DateTimeImmutable $now = null): self
    {
        $zone = new \DateTimeZone($timezone);
        $now = ($now ?? new \DateTimeImmutable())->setTimezone($zone);
        $from = trim($request->query->getString('from'));
        $to = trim($request->query->getString('to'));
        if ($from !== '' || $to !== '') {
            $a = $from !== '' ? self::parse($from, $zone) : null;
            $b = $to !== '' ? self::parse($to, $zone) : null;
            if (($from === '' || $a !== null) && ($to === '' || $b !== null) && ($a === null || $b === null || $a < $b)) {
                $label = sprintf('%s – %s', $a?->format('Y-m-d H:i') ?? 'start', $b?->format('Y-m-d H:i') ?? 'now');

                return new self(self::utc($a), self::utc($b), 'custom', $label, $b === null);
            }
        }

        $key = $request->query->getString('range', self::DEFAULT);
        $key = in_array($key, self::PRESETS, true) ? $key : self::DEFAULT;

        return match ($key) {
            'today' => new self(self::utc($now->setTime(0, 0)), null, 'today', 'Today', true),
            '24h' => new self(self::utc($now->modify('-24 hours')), null, '24h', 'Last 24 hours', true),
            '7d' => new self(self::utc($now->modify('-7 days')), null, '7d', 'Last 7 days', true),
            '30d' => new self(self::utc($now->modify('-30 days')), null, '30d', 'Last 30 days', true),
            '90d' => new self(self::utc($now->modify('-90 days')), null, '90d', 'Last 90 days', true),
            default => new self(null, null, 'all', 'All time', true),
        };
    }

    /**
     * Bucket size for a time series over this range: hours up to two days, else days. An open
     * start ("all") is resolved by the caller from the first row, so `$firstSeen` stands in.
     */
    public function bucket(\DateTimeImmutable $now, ?\DateTimeImmutable $firstSeen = null): string
    {
        $start = $this->from ?? $firstSeen ?? $now;
        $end = $this->to ?? $now;

        return ($end->getTimestamp() - $start->getTimestamp()) <= 2 * 86400 ? 'hour' : 'day';
    }

    /** @return array{key: string, label: string, from: string|null, to: string|null, relative: bool} */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'from' => $this->from?->format(DATE_ATOM),
            'to' => $this->to?->format(DATE_ATOM),
            'relative' => $this->relative,
        ];
    }

    /** SQL bounds for a UTC `timestamp` column, as strings Doctrine and DBAL both accept. @return array{0: string|null, 1: string|null} */
    public function sql(): array
    {
        return [$this->from?->format('Y-m-d H:i:s'), $this->to?->format('Y-m-d H:i:s')];
    }

    private static function parse(string $value, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        foreach (['!Y-m-d', 'Y-m-d\TH:i', 'Y-m-d H:i', 'Y-m-d\TH:i:s'] as $format) {
            $d = \DateTimeImmutable::createFromFormat($format, $value, $zone);
            if ($d !== false) {
                return $d;
            }
        }

        return null;
    }

    private static function utc(?\DateTimeImmutable $d): ?\DateTimeImmutable
    {
        return $d?->setTimezone(new \DateTimeZone('UTC'));
    }
}
