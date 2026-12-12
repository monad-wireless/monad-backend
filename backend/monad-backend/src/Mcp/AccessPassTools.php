<?php

namespace App\Mcp;

use App\Access\AccessPassCode;
use App\Entity\AccessPass;
use App\Entity\Quest;
use App\Repository\AccessPassRepository;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Event passes over MCP (2026-12-09): the same rows the admin edits at /admin/access-pass.
 *
 * A pass is what a printed event QR stands for (see AccessPass). These tools list, create and
 * change passes; they never delete one, for the reason the admin does not: `users.access_pass_id`
 * is the provenance of every guest a pass minted. They never change a code either, because that
 * makes every printed QR of the pass useless; a new code is a new pass.
 *
 * Times: a value without an offset is read in MONAD_ADMIN_TIMEZONE (Europe/Bratislava), exactly as
 * `app:access-pass:create` and the admin form read it, and every time is returned in that zone.
 */
class AccessPassTools
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AccessPassRepository $passes,
        private readonly ValidatorInterface $validator,
        #[Autowire(env: 'MONAD_ADMIN_TIMEZONE')]
        private readonly string $timezone,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_access_pass_list',
        description: <<<'TXT'
            List every event pass (guest login by QR), newest window first.

            `state` is the field to read: `open` (visitors can join now), `not_started`, `ended`
            or `revoked`. `guests` is the number of guest accounts the pass has minted so far.
            Times are in the admin timezone. Guest accounts keep working until `usable_until`
            (valid_to + 6 h) so uploads in flight finish; a revoked pass has no grace.

            The QR holds `qr_url`. Print it from `admin_url` ("QR to print").
            TXT,
    )]
    public function passList(): array
    {
        $now = new \DateTimeImmutable();
        $rows = array_map(
            fn (AccessPass $p): array => $this->describe($p, $now),
            $this->passes->findBy([], ['validFrom' => 'DESC']),
        );

        return [
            'passes' => $rows,
            'summary' => [
                'total' => count($rows),
                'open' => count(array_filter($rows, static fn (array $r): bool => $r['state'] === 'open')),
            ],
        ];
    }

    /**
     * @param list<string>|null $quests
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_access_pass_create',
        description: <<<'TXT'
            Create an event pass and return its code and QR URL.

            label:        shown to the visitor before joining, e.g. "FIIT Open Day 2026" (max 120)
            cohort:       copied onto every guest account, e.g. "dod-2026" (lowercase, digits, dashes, max 16)
            valid_from:   when visitors can start joining, e.g. "2026-12-11 07:00"
            valid_to:     when joining stops (exclusive), e.g. "2026-12-11 18:00"
            max_accounts: cap on guest accounts; omit for no cap
            prefix:       readable start of the code (default "event"); 20 random characters follow
            note:         operator note, never shown to visitors
            quests:       names of the only quests its guests see and can start; omit or [] for
                          every public quest. Operator-only quests are refused here.

            A time without an offset is read in the admin timezone (Europe/Bratislava). The code is
            generated and is the secret inside the QR: anyone who has it can mint a guest account
            while the pass is open.
            TXT,
    )]
    public function passCreate(
        string $label,
        string $cohort,
        string $valid_from,
        string $valid_to,
        ?int $max_accounts = null,
        string $prefix = 'event',
        ?string $note = null,
        ?array $quests = null,
    ): array {
        try {
            $from = $this->parseTime($valid_from);
            $to = $this->parseTime($valid_to);
        } catch (\Exception $e) {
            return ['error' => 'Cannot read valid_from or valid_to: ' . $e->getMessage()];
        }
        $scope = $this->resolveQuests($quests ?? []);
        if (is_string($scope)) {
            return ['error' => $scope];
        }

        $pass = new AccessPass(AccessPassCode::generate($prefix), trim($label), trim($cohort), $from, $to, $max_accounts);
        if ($note !== null && trim($note) !== '') {
            $pass->setNote($note);
        }
        foreach ($scope as $quest) {
            $pass->addQuest($quest);
        }
        if (($errors = $this->violations($pass)) !== null) {
            return $errors;
        }
        $this->entityManager->persist($pass);
        $this->entityManager->flush();

        return ['created' => $this->describe($pass, new \DateTimeImmutable())];
    }

    /**
     * @param list<string>|null $quests
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_access_pass_update',
        description: <<<'TXT'
            Change an event pass. Only the fields you pass change.

            code:         the pass to change; the bare code or its QR URL
            label, cohort, valid_from, valid_to, note: as in lab_access_pass_create
            max_accounts: new cap; 0 removes the cap
            revoke:       true stops the pass at once (every guest of it is refused, no grace);
                          false lifts a revocation
            quests:       replaces the quest list (names); [] = every public quest again.
                          Applies at once to the quest list and to every quest start.

            The check runs live on every guest request, so a moved window or a revocation applies
            immediately and needs no job. Changing `cohort` affects only guests minted afterwards:
            existing accounts keep the cohort they were given. The code cannot be changed here,
            because that would make every printed QR useless; create a new pass instead.
            TXT,
    )]
    public function passUpdate(
        string $code,
        ?string $label = null,
        ?string $cohort = null,
        ?string $valid_from = null,
        ?string $valid_to = null,
        ?int $max_accounts = null,
        ?string $note = null,
        ?bool $revoke = null,
        ?array $quests = null,
    ): array {
        $parsed = AccessPassCode::parse($code);
        $pass = $parsed === null ? null : $this->passes->findByCode($parsed);
        if ($pass === null) {
            return ['error' => sprintf('No access pass with code "%s".', $code)];
        }
        // Resolved before anything changes, so an unknown name leaves the row untouched.
        $scope = $quests === null ? null : $this->resolveQuests($quests);
        if (is_string($scope)) {
            return ['error' => $scope];
        }

        $changed = [];
        if ($scope !== null) {
            foreach ($pass->getQuests()->toArray() as $old) {
                $pass->removeQuest($old);
            }
            foreach ($scope as $quest) {
                $pass->addQuest($quest);
            }
            $changed[] = 'quests';
        }
        try {
            if ($valid_from !== null) {
                $pass->setValidFrom($this->parseTime($valid_from));
                $changed[] = 'valid_from';
            }
            if ($valid_to !== null) {
                $pass->setValidTo($this->parseTime($valid_to));
                $changed[] = 'valid_to';
            }
        } catch (\Exception $e) {
            $this->entityManager->refresh($pass);

            return ['error' => 'Cannot read valid_from or valid_to: ' . $e->getMessage()];
        }
        if ($label !== null) {
            $pass->setLabel(trim($label));
            $changed[] = 'label';
        }
        if ($cohort !== null) {
            $pass->setCohort(trim($cohort));
            $changed[] = 'cohort';
        }
        if ($max_accounts !== null) {
            $pass->setMaxAccounts($max_accounts === 0 ? null : $max_accounts);
            $changed[] = 'max_accounts';
        }
        if ($note !== null) {
            $pass->setNote(trim($note) === '' ? null : $note);
            $changed[] = 'note';
        }
        if ($revoke === true && $pass->getRevokedAt() === null) {
            $pass->revoke();
            $changed[] = 'revoked';
        } elseif ($revoke === false && $pass->getRevokedAt() !== null) {
            $pass->setRevokedAt(null);
            $changed[] = 'revoked';
        }

        if ($changed === []) {
            return ['error' => 'Nothing to change. Pass at least one field that differs.'];
        }
        if (($errors = $this->violations($pass)) !== null) {
            // The entity is managed: without the refresh a later flush in this process would
            // write the refused values.
            $this->entityManager->refresh($pass);

            return $errors;
        }
        $this->entityManager->flush();

        return ['updated' => $this->describe($pass, new \DateTimeImmutable()), 'changed' => $changed];
    }

    /**
     * Quest names to entities, or the error to return. Operator quests are refused: a guest never
     * sees one, so listing it would read as allowed and do nothing.
     *
     * @param array<mixed> $names
     * @return list<Quest>|string
     */
    private function resolveQuests(array $names): array|string
    {
        $found = [];
        foreach ($names as $name) {
            if (!is_string($name) || trim($name) === '') {
                return 'quests must be a list of quest names.';
            }
            $quest = $this->entityManager->getRepository(Quest::class)->findOneBy(['name' => trim($name)]);
            if ($quest === null) {
                return sprintf('No quest named "%s". lab_quest_list gives the names.', $name);
            }
            if ($quest->isOperatorOnly()) {
                return sprintf('Quest "%s" is operator-only; guests never see it.', $name);
            }
            $found[] = $quest;
        }

        return $found;
    }

    /** A time without an offset is admin wall time, as on the CLI and in the admin form. */
    private function parseTime(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, $this->zone());
    }

    private function zone(): \DateTimeZone
    {
        return new \DateTimeZone($this->timezone !== '' ? $this->timezone : 'UTC');
    }

    /** @return array{error: string, violations: list<string>}|null */
    private function violations(AccessPass $pass): ?array
    {
        $errors = $this->validator->validate($pass);
        if (count($errors) === 0) {
            return null;
        }
        $messages = [];
        foreach ($errors as $error) {
            $messages[] = sprintf('%s: %s', $error->getPropertyPath(), $error->getMessage());
        }

        return ['error' => 'The pass is not valid; nothing was saved.', 'violations' => $messages];
    }

    /** @return array<string, mixed> */
    private function describe(AccessPass $pass, \DateTimeImmutable $now): array
    {
        $zone = $this->zone();
        $at = static fn (?\DateTimeImmutable $t): ?string => $t?->setTimezone($zone)->format(\DateTimeInterface::ATOM);

        return [
            'code' => $pass->getCode(),
            'label' => $pass->getLabel(),
            'cohort' => $pass->getCohort(),
            'state' => $pass->stateAt($now),
            'valid_from' => $at($pass->getValidFrom()),
            'valid_to' => $at($pass->getValidTo()),
            'usable_until' => $at($pass->usableUntil()),
            'max_accounts' => $pass->getMaxAccounts(),
            'guests' => $this->passes->countAccounts($pass),
            'revoked_at' => $at($pass->getRevokedAt()),
            'note' => $pass->getNote(),
            // [] = every public quest.
            'quests' => array_values(array_map(static fn (Quest $q): string => $q->getName(), $pass->getQuests()->toArray())),
            'qr_url' => AccessPassCode::url($pass->getCode()),
            'admin_url' => '/admin/print/passes/' . $pass->getCode() . '/qr',
            'timezone' => $zone->getName(),
        ];
    }
}
