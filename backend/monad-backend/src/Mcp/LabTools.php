<?php

namespace App\Mcp;

use App\Entity\LabPlacement;
use App\Entity\Quest;
use App\Entity\QuestRevision;
use App\Entity\QuestStep;
use App\Entity\User;
use App\Enum\QuestStepType;
use App\Lab\Contract\CountingContracts;
use App\Quest\Live\LiveEngineSpecs;
use App\Quest\QuestRevisionWriter;
use App\Repository\LabPlacementRepository;
use App\Service\GroundTruthService;
use App\Service\LabConfigService;
use App\Service\MarkerService;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The lab's authoring surface.
 *
 * Every tool here writes to or reads from the live database, which is the point: the previous
 * design shipped quest definitions as JSON inside the container image, so changing what a
 * participant is told meant a rebuild, a registry push and a deploy. Content that changes between
 * sessions cannot live in the deployment artefact.
 *
 * Reads are cheap and unguarded beyond the firewall; writes are attributed to the authenticated
 * account, so `quests.created_by` answers "who wrote this" without a second audit table.
 */
class LabTools
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MarkerService $markers,
        private readonly LabConfigService $labConfig,
        private readonly GroundTruthService $groundTruth,
        private readonly Security $security,
        private readonly ValidatorInterface $validator,
        private readonly QuestRevisionWriter $revisions,
        private readonly \App\Repository\RunNoteRepository $runNotes,
    ) {
    }

    /**
     * List every quest with its step count and availability window.
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_quest_list',
        description: <<<'TXT'
            List all quests with their status, window, points, duration and step count.

            `status` is the field to read: `live` (a participant can run it now), `scheduled`
            (opens later) or `hidden` (its window has closed). It is computed against the clock,
            so a listing never needs two timestamps compared by hand to answer "is this on?".

            Change any of it with lab_quest_update, which never touches the steps.
            TXT,
    )]
    public function questList(): array
    {
        $quests = $this->entityManager->getRepository(Quest::class)->findBy([], ['availableFrom' => 'DESC']);

        $rows = array_map(fn (Quest $q): array => [
            'name' => $q->getName(),
            // First, because it is the question. Two timestamps are the evidence for it,
            // and a reader should not have to do the comparison to learn whether anybody
            // can run the thing right now.
            'status' => self::describeWindow($q),
            // IP-145. Listed because its absence is what made a broken re-scope expensive to
            // find: an operator quest and a public one looked identical here, so the only way
            // to check the gate was to read the whole quest back or hit the public API.
            'audience' => $q->getAudience(),
            'revision' => $q->getRevision(),
            'points' => $q->getPoints(),
            'available_from' => $q->getAvailableFrom()?->format(\DateTimeInterface::ATOM),
            'available_to' => $q->getAvailableTo()?->format(\DateTimeInterface::ATOM),
            'estimated_duration' => $q->getEstimatedDuration(),
            'steps' => $q->getSteps()->count(),
            'created_by' => $q->getCreatedBy()?->getEmail(),
        ], $quests);

        $live = array_values(array_filter($rows, static fn (array $r): bool => $r['status'] === 'live'));

        return [
            'quests' => $rows,
            // The summary an operator actually opens this tool for.
            'summary' => [
                'total' => count($rows),
                'live' => count($live),
                'live_names' => array_column($live, 'name'),
            ],
        ];
    }

    /**
     * Read one quest back in the exact shape lab_quest_write accepts.
     *
     * Round-tripping matters more than it looks: these are the instructions a pre-registered
     * experiment gave its participants, and "what were they actually told" has to stay answerable
     * months later. Read, edit one field, write back.
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_quest_read',
        description: 'Read a quest by name, including every step, in the same shape lab_quest_write accepts.',
    )]
    public function questRead(string $name): array
    {
        $quest = $this->entityManager->getRepository(Quest::class)->findOneBy(['name' => $name]);
        if ($quest === null) {
            return ['error' => sprintf('No quest named "%s".', $name)];
        }

        $steps = $quest->getSteps()->toArray();
        usort($steps, static fn (QuestStep $a, QuestStep $b): int => $a->getOrder() <=> $b->getOrder());

        return [
            'name' => $quest->getName(),
            'description' => $quest->getDescription(),
            'available_from' => $quest->getAvailableFrom()?->format(\DateTimeInterface::ATOM),
            'available_to' => $quest->getAvailableTo()?->format(\DateTimeInterface::ATOM),
            'points' => $quest->getPoints(),
            'estimated_duration' => $quest->getEstimatedDuration(),
            'required_capabilities' => $quest->getRequiredCapabilities(),
            // IP-145. Returned so a read really does round-trip into a write: without these
            // two, "read, edit one field, write back" would silently reset an operator quest
            // to public and drop its route pool.
            'audience' => $quest->getAudience(),
            'route_policy' => $quest->getRoutePolicy(),
            'created_by' => $quest->getCreatedBy()?->getEmail(),
            // Informational: lab_quest_write ignores it and assigns the next revision itself.
            'revision' => $quest->getRevision(),
            'steps' => array_map(static fn (QuestStep $s): array => [
                'order' => $s->getOrder(),
                'name' => $s->getName(),
                'type' => $s->getType()?->value,
                'config' => $s->getConfig(),
            ], $steps),
        ];
    }

    /**
     * The published step sets of one quest, newest first, with how many runs each one served.
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_quest_revisions',
        description: 'History of one quest by name: every published step set (revision, when, by whom, '
            . 'through which path, required capabilities, steps) newest first, and how many enrollments '
            . 'started on each. Revision 1 of a quest that existed before 2026-10-15 is its steps at '
            . 'migration time (source "migration"); runs before that carry quest_revision NULL and their '
            . 'own step_snapshot.',
    )]
    public function questRevisions(string $name, bool $include_steps = true): array
    {
        $quest = $this->entityManager->getRepository(Quest::class)->findOneBy(['name' => $name]);
        if ($quest === null) {
            return ['error' => sprintf('No quest named "%s".', $name)];
        }

        $runs = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT quest_revision, COUNT(*) AS n FROM quest_enrollments WHERE quest_id = :q GROUP BY quest_revision',
            ['q' => (string) $quest->getId()],
        ) as $row) {
            $runs[$row['quest_revision'] === null ? 'unrecorded' : (string) $row['quest_revision']] = (int) $row['n'];
        }

        $revisions = $this->entityManager->getRepository(QuestRevision::class)->findBy(['quest' => $quest], ['revision' => 'DESC']);

        return [
            'name' => $quest->getName(),
            'current_revision' => $quest->getRevision(),
            'runs_before_revisions' => $runs['unrecorded'] ?? 0,
            'revisions' => array_map(static fn (QuestRevision $r): array => [
                'revision' => $r->getRevision(),
                'published_at' => $r->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'source' => $r->getSource(),
                'author' => $r->getAuthor()?->getEmail(),
                'runs' => $runs[(string) $r->getRevision()] ?? 0,
                'required_capabilities' => $r->getRequiredCapabilities(),
            ] + ($include_steps ? ['steps' => $r->getSteps()] : []), $revisions),
        ];
    }

    /**
     * Create or replace a quest.
     *
     * Keyed on name, and replacing rather than merging: the payload is the definition, so a step
     * dropped from it disappears instead of lingering at whatever order it held.
     *
     * @param list<array{order: int, name: string, type: string, config?: array<string, mixed>}> $steps
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_quest_write',
        description: <<<'TXT'
            Create or replace a quest by name. Steps are [{order, name, type, config}]; types are
            start, wait, scan_qr, connect_to_ap, walk_to, find_ble_device, sensor_capture,
            ble_advertise, probe, observe, live, finish.

            A live step is driven by the server: config.engine names the engine and config.options
            configures it. `radio_hunt` needs options.floor and options.targets (the probe target
            shape) and features.broadcast on the start step; optional rounds, guidance
            ({"position": 1, "pattern": 1, "none": 1} draws one arm per treasure by weight),
            dwell_seconds, zone_radius_m, min_separation_m, skip_after_seconds, crew_question,
            count_question (null asks nothing), pool. `questions` needs options.questions, a list
            of {id, prompt, kind: number|choice, ...}. The quest requires quest.live.v1
            automatically, so an app build without live steps is never offered it.

            Prefer `monad-knowledge lab quest-build` over hand-authoring a probe quest. It reads the
            surveyed placements out of PostGIS and writes the targets, so a card that moves costs a
            regenerate rather than a hand edit that nothing checks.

            A probe step (IP-140) is "scan one of these surveyed points, then hold still". It needs
            config.dwell_seconds and config.targets, each target {value, label, room, kind} with
            kind one of card|node. One target makes a treasure-hunt leg; many make a fingerprint
            probe that accepts whichever code the participant is standing at. A probe does NOT put
            the radio on air — see the features block below.

            The identity broadcast is SESSION-scoped, declared once on the start step as
            config.features {broadcast, track, witness, illuminator}. Every field defaults to false,
            so a quest that wants the frame on air across the whole run must say so. That is what
            keeps the trajectory between two probes recorded, and it is why a probe quest without
            features.broadcast records dwells with nothing broadcasting.

            A scan_qr step needs config.expected_value — that string is what the participant's scan
            is matched against, and lab_marker_svg renders it.

            A ble_advertise step needs config.duration_seconds; it broadcasts the lab identity
            frame (derived from the bundle's advertise namespace, never authored into the quest)
            and iOS honours it only while the app is in the foreground. The quest's
            required_capabilities gains "ble.advertise" automatically, so handsets that cannot
            broadcast are never offered it. Do not combine it with features.broadcast: a
            block-bracketing quest is correct only when the on-air interval equals the labelled one.

            Do NOT author connect_to_ap on this deployment: there is no AP to associate to and the
            run would block. Its credential comes from the bundle via config.ap_id, never from the
            quest — step config is served to every authenticated caller.

            `audience` is public (default) or operator (IP-145). An operator quest is filtered OUT
            of the participant listing and answers 404 on start for anyone without the role — never
            403 and never a QuestAvailability reason, because a reason discloses that a withheld
            quest exists. `lab quest-build --track` sets it, since a tracked take is an operator
            take by construction.

            `route_pool` is a LIST of routes, each a list of target keys:
            [["MONAD-FP-15","monad02",...], ["monad07",...]]. Omit it and the quest serves its
            declared step order, which is the default and what every quest did before IP-145.
            Supply it and each enrollment draws one route, recorded on the enrollment.

            A pool is PRE-GENERATED by `monad-knowledge lab quest-build --pool N` and never
            computed here: the rule that keeps a walk from crossing a wall reads PostGIS, which
            this backend cannot see, and a second implementation of it would diverge silently
            because an unwalkable leg still renders as a short line on a plan.

            Both fields are omitted-means-unchanged, so a generator that predates them is unaffected.

            VERSIONING (2026-10-15). A quest is ONE row per name, edited in place; the name is
            unique. Writing a name that exists REPLACES that quest, including one that has been
            run: every enrollment froze its own steps. When the steps differ from the stored
            ones, the quest's revision goes up by one and the full step set is appended to its
            history (lab_quest_revisions); an identical write changes nothing. Never publish a
            "v2" under a new name: that is a second quest in the app's list.
            `available_from` may be omitted on a replace, which keeps the live window; a new
            quest needs it.
            TXT,
    )]
    public function questWrite(
        string $name,
        string $description,
        array $steps,
        ?string $available_from = null,
        ?string $available_to = null,
        ?int $estimated_duration = null,
        float $points = 0.0,
        ?string $audience = null,
        ?array $route_pool = null,
    ): array {
        $author = $this->security->getUser();
        if (!$author instanceof User) {
            return ['error' => 'No authenticated account; cannot attribute the quest.'];
        }

        $repository = $this->entityManager->getRepository(Quest::class);
        $quest = $repository->findOneBy(['name' => $name]);
        $existed = $quest !== null;
        $quest ??= new Quest();

        $quest->setName($name);
        $quest->setDescription($description);
        $quest->setCreatedBy($author);
        $quest->setPoints($points);
        $quest->setEstimatedDuration($estimated_duration);

        // IP-145. Omitted means unchanged on a replace and `public` on a create, so a
        // generator that has never heard of these fields keeps working unchanged.
        if ($audience !== null) {
            $quest->setAudience($audience);
        }
        // A LIST of routes, not a policy object, and that is forced rather than chosen: this
        // parameter's JSON schema comes from the PHP type hint, and `array` renders as a JSON
        // array. An object would be rejected by the client before it ever arrived.
        //
        // It is also the better shape. The tool cannot be handed a malformed policy, because
        // it does not accept one: the mode is implied by presence, and the wrapper is built
        // here from a list it has already validated.
        if ($route_pool !== null) {
            $routes = array_values(array_filter(
                $route_pool,
                static fn ($r): bool => is_array($r) && $r !== [],
            ));
            $quest->setRoutePolicy($routes === [] ? null : ['mode' => 'pool', 'routes' => $routes]);
        }

        if ($available_from === null && !$existed) {
            return ['error' => sprintf('"%s" is a new quest: available_from is required.', $name)];
        }
        try {
            // Omitted on a replace means the live window stands, so republishing a quest's
            // steps never moves its opening date.
            if ($available_from !== null) {
                $quest->setAvailableFrom(new \DateTime($available_from));
                $quest->setAvailableTo($available_to !== null ? new \DateTime($available_to) : null);
            } elseif ($available_to !== null) {
                $quest->setAvailableTo(new \DateTime($available_to));
            }
        } catch (\Exception $e) {
            return ['error' => 'Unparseable date: ' . $e->getMessage()];
        }

        $warnings = [];
        $requiredCapabilities = [];
        // The one cross-step check worth making here: a probe records a dwell, and a dwell with
        // nothing on air is a participant standing still for thirty seconds for no reason. The
        // symptom is a gap in the trajectory rather than an error, so it has to be caught at
        // authoring time.
        $hasProbe = false;
        $broadcastDeclared = false;
        $trackDeclared = false;

        // IP-157: every step is built and validated against its type's schema BEFORE the old
        // steps are deleted, so an invalid payload leaves the stored quest untouched. Violations
        // are an error, not a warning: this is the same rule the admin form and the API enforce,
        // and an `observe` step without `min_readings` must not reach a phone from any path.
        /** @var list<QuestStep> $built */
        $built = [];
        $violations = [];
        /** @var array<int, string> $liveNeedsBroadcast step number to engine key */
        $liveNeedsBroadcast = [];

        foreach ($steps as $i => $data) {
            $type = QuestStepType::tryFrom($data['type'] ?? '');
            if ($type === null) {
                return ['error' => sprintf('Step %d: unknown type "%s".', $i, $data['type'] ?? '')];
            }

            if ($type === QuestStepType::CONNECT_TO_AP) {
                $warnings[] = sprintf(
                    'Step %d asks the phone to join an access point. None exists on this deployment '
                    . '(monitor-mode injection, no AP), so the run will abort at that step.',
                    $i,
                );
            }

            $config = $data['config'] ?? [];
            if ($type === QuestStepType::SCAN_QR && ($config['expected_value'] ?? '') === '') {
                $warnings[] = sprintf('Step %d is a scan with no expected_value: it matches any code.', $i);
            }

            if ($type === QuestStepType::BLE_ADVERTISE) {
                $requiredCapabilities[] = 'ble.advertise';
                $warnings[] = sprintf(
                    'Step %d broadcasts the lab identity frame. iOS honours it only in the '
                    . 'foreground, and the quest now requires the ble.advertise capability.',
                    $i,
                );
            }

            if ($type === QuestStepType::PROBE) {
                $requiredCapabilities[] = 'ble.advertise';
                $requiredCapabilities[] = 'camera.qr';
                $hasProbe = true;

                if (($config['targets'] ?? []) === []) {
                    $warnings[] = sprintf(
                        'Step %d is a probe with no targets: nothing can satisfy it.',
                        $i,
                    );
                }
                foreach ((array) ($config['targets'] ?? []) as $t) {
                    if (!is_array($t) || !in_array($t['kind'] ?? null, ['card', 'node'], true)) {
                        $warnings[] = sprintf(
                            'Step %d has a target with no kind (card|node). A dwell at a node sits '
                            . 'at zero distance from one link end and cannot be pooled with one on '
                            . 'open floor, so the analysis needs the tag.',
                            $i,
                        );
                        break;
                    }
                }
            }

            if ($type === QuestStepType::START) {
                $features = (array) ($config['features'] ?? []);
                $broadcastDeclared = ($features['broadcast'] ?? false) === true;
                // See QuestPreflight for why this is `pose.track` and not `lidar.mesh`.
                $trackDeclared = ($features['track'] ?? false) === true;
            }

            // Same derivation and the same sentence as QuestPreflight, by design.
            if ($type === QuestStepType::LIVE) {
                array_push($requiredCapabilities, ...LiveEngineSpecs::capabilitiesOf((array) $config));
                $liveEngine = LiveEngineSpecs::find($config['engine'] ?? null);
                if ($liveEngine?->needsBroadcast() === true) {
                    $liveNeedsBroadcast[$i] = $liveEngine->key();
                }
            }

            // IP-162: a room-sweep Counting step is a software contract an older build would
            // misread as five partial views. Same derivation as QuestPreflight, by design.
            if ($type === QuestStepType::OBSERVE && CountingContracts::isSweepConfig((array) $config)) {
                $requiredCapabilities[] = CountingContracts::CAPABILITY_ROOM_SWEEP;
            }

            $step = new QuestStep();
            $step->setName($data['name'] ?? null);
            $step->setType($type);
            $step->setOrder($data['order'] ?? $i);
            $step->setConfig((array) $config);

            // Only the config property: `quest` is not set yet, and its NotNull is not the question.
            foreach ($this->validator->validateProperty($step, 'config') as $violation) {
                $violations[] = sprintf('Step %d (%s): %s', $i, $type->value, $violation->getMessage());
            }

            $built[] = $step;
        }

        if ($violations !== []) {
            return [
                'error' => sprintf('%d step config violation(s); nothing was written.', count($violations)),
                'violations' => $violations,
            ];
        }

        if ($hasProbe && !$broadcastDeclared) {
            $warnings[] = 'This quest has probe steps but its start step does not declare '
                . 'features.broadcast. Every feature defaults to false, so the identity frame will '
                . 'never go on air and each dwell records a participant standing still while no '
                . 'receiver can hear them. Add {"features": {"broadcast": true}} to the start step.';
        }

        if (!$broadcastDeclared) {
            foreach ($liveNeedsBroadcast as $i => $engineKey) {
                $warnings[] = sprintf(
                    'Step %d runs the %s engine, which needs the phone on air, but the start step does not '
                    . 'declare features.broadcast: no sensor will hear the player.',
                    $i,
                    $engineKey,
                );
            }
        }

        // A session-scoped broadcast needs the peripheral role exactly as a `ble_advertise` step
        // does. Derived here as well as in QuestPreflight because this method duplicates that
        // logic by design — the class docblock there requires the two to agree — and a quest
        // whose ONLY radio role is `features.broadcast` (Counting) otherwise declares nothing and
        // is offered to a handset that cannot broadcast. Those runs record their readings with
        // nothing on air, so every one is a number with no position.
        if ($broadcastDeclared) {
            $requiredCapabilities[] = 'ble.advertise';
        }

        if ($trackDeclared) {
            $requiredCapabilities[] = 'pose.track';
        }

        // `setRequiredCapabilities` dedupes, so the probe/advertise/broadcast overlap is fine.
        // Set before publishing: the revision records them.
        $quest->setRequiredCapabilities($requiredCapabilities);

        $this->entityManager->persist($quest);
        $published = $this->revisions->publish($quest, $built, $author, QuestRevision::SOURCE_MCP);
        // Inserts the new steps, the quest row and the revision, so a unique (quest_id, order)
        // collision or an over-long name lands here.
        $this->flushOrExplain(sprintf('Writing quest "%s"', $name));

        return [
            'action' => $existed ? 'replaced' : 'created',
            'name' => $name,
            'revision' => $published['revision'],
            'steps_changed' => $published['changed'],
            'steps' => count($steps),
            'warnings' => $warnings,
            'markers' => array_column($this->markers->markers(), 'value'),
        ];
    }

    /**
     * Flush, and say WHY when the database refuses.
     *
     * Every write tool here ends in a flush, and a constraint violation escaping one is the
     * most useful error this class can produce — it is the database explaining that the
     * write contradicts something real. The MCP SDK's catch-all turns any escaping Throwable
     * into a bare "Error while executing tool" for the caller and, before
     * {@see \App\Log\ContextRenderingLogger}, one contextless line in the log. On 2026-09-20
     * that combination cost an evening: a foreign key on `quest_step_completions` was read as
     * a payload-size ceiling, and three wrong theories were tested before the constraint was
     * found written in this server's own instructions.
     *
     * {@see \Mcp\Exception\ToolCallException} is the one exception class the SDK renders back
     * to the caller instead of swallowing, so the reason reaches whoever made the call rather
     * than only the log nobody is tailing.
     *
     * `$hint` carries what the message alone will not tell a reader: which constraint is
     * likely, and what to do. Leave it empty when the driver message is self-explaining —
     * a guessed hint on an unexpected failure is worse than none.
     */
    private function flushOrExplain(string $attempt, string $hint = ''): void
    {
        try {
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            throw $this->explain($e, $attempt, $hint);
        }
    }

    /**
     * The exception the caller should see, built from the one the database threw.
     *
     * Separate from {@see flushOrExplain} because a write is not always one flush:
     * `placementsWrite` runs a delete and a flush inside `wrapInTransaction`, and the guard
     * has to sit outside that call to cover both halves and the rollback.
     */
    private function explain(\Throwable $e, string $attempt, string $hint = ''): ToolCallException
    {
        return new ToolCallException(
            rtrim(sprintf('%s failed: %s %s', $attempt, $e->getMessage(), $hint)),
            previous: $e,
        );
    }

    /** @return array<string, mixed> */
    #[McpTool(name: 'lab_quest_delete', description: 'Delete a quest and its steps by name.')]
    public function questDelete(string $name): array
    {
        $quest = $this->entityManager->getRepository(Quest::class)->findOneBy(['name' => $name]);
        if ($quest === null) {
            return ['error' => sprintf('No quest named "%s".', $name)];
        }

        $this->entityManager->remove($quest);
        $this->flushOrExplain(
            sprintf('Deleting quest "%s"', $name),
            'A quest that has been run is referenced by quest_enrollments, which is NOT set to '
            . 'cascade: deleting it would take the runs with it, so the database refuses. Hide '
            . 'it instead with lab_quest_update available_to: "now".',
        );

        return ['deleted' => $name];
    }

    /**
     * Change anything on the quest **row**, and nothing on its steps.
     *
     * The tool for a quest somebody has already run. `quest_enrollments.quest_id` and
     * `quest_step_completions.step_id` both carry no `ON DELETE` clause, so Postgres
     * refuses to drop a quest that holds run records — the database protecting
     * measurement provenance, and exactly right. The same guard means
     * `lab_quest_write` cannot be used to re-time one either: it replaces the step
     * rows, and those rows are what the completions point at.
     *
     * So every quest-row field lives here, in **one** tool rather than one tool per
     * field. `lab_quest_retire`, `lab_quest_schedule` and `lab_quest_points` would
     * have been three write paths to one row, and the second one written would
     * eventually disagree with the first about what "not offered" means.
     *
     * Only fields that are passed are changed. Omitting one leaves it alone, which is
     * what makes "hide this" a single argument rather than a read-modify-write.
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_quest_update',
        description: <<<'TXT'
            Change a quest's window, points, description or duration WITHOUT touching its steps.

            This is the tool for a quest somebody has already run. lab_quest_delete refuses those
            — the database will not drop a quest holding run records — and lab_quest_write cannot
            re-time one either, because it replaces the step rows the completions point at.

            Only the fields you pass are changed. Everything else is left alone.

            To HIDE a quest:            available_to = "now"
            To re-open one:             available_to = "never"   (clears the end date)
            To schedule a close:        available_to = "2027-06-30T23:59:00+00:00"
            To open it later:           available_from = "2026-09-01T06:00:00+00:00"
            To arm or disarm points:    points = 120   /   points = 0
            To scope it to operators:   audience = "operator"   (or "public" to un-scope)
            To RENAME one:              new_name = "Counting"

            The name is what a participant reads in the catalogue, so a retired generation must be
            renamed out of the way BEFORE the live one takes the bare name. Every other tool here
            finds a quest by name, so a duplicate name makes `lab_quest_read` ambiguous: this
            refuses one rather than creating it.

            Dates are anything PHP's DateTime parses: "now", "+2 weeks", an ISO timestamp. The
            literal "never" is the one special value and it clears available_to.

            A hidden quest keeps its enrolments, its step completions and its history. It simply
            stops being offered, which is what hiding means when the data has to survive.
            TXT,
    )]
    public function questUpdate(
        string $name,
        ?string $new_name = null,
        ?string $available_from = null,
        ?string $available_to = null,
        ?float $points = null,
        ?string $description = null,
        ?int $estimated_duration = null,
        ?string $audience = null,
    ): array {
        $quest = $this->entityManager->getRepository(Quest::class)->findOneBy(['name' => $name]);
        if ($quest === null) {
            return ['error' => sprintf('No quest named "%s".', $name)];
        }

        $changed = [];

        // Applied before anything else, because it is the one field that can be refused for a
        // reason outside this quest. Doing it first means a refusal leaves the row exactly as it
        // was, rather than half-updated with a window nobody asked to move.
        //
        // Renaming is here rather than on `lab_quest_write` for the reason the audience is: a
        // write replaces the step rows a completion points at, so it is unusable on any quest
        // somebody has already run — which is every quest worth renaming.
        if ($new_name !== null) {
            $trimmed = trim($new_name);
            if ($trimmed === '') {
                return ['error' => 'new_name cannot be blank.'];
            }
            if (mb_strlen($trimmed) > 255) {
                return ['error' => 'new_name cannot be longer than 255 characters.'];
            }
            if ($trimmed !== $name) {
                $taken = $this->entityManager->getRepository(Quest::class)->findOneBy(['name' => $trimmed]);
                if ($taken !== null) {
                    return ['error' => sprintf(
                        'A quest named "%s" already exists (%s). Rename that one out of the way first: '
                        . 'every tool here finds a quest by name, so two rows sharing one makes the '
                        . 'other reads ambiguous.',
                        $trimmed,
                        self::describeWindow($taken),
                    )];
                }
                $quest->setName($trimmed);
                $changed['name'] = $trimmed;
            }
        }

        if ($available_from !== null) {
            try {
                $opensAt = new \DateTime($available_from);
            } catch (\Exception $e) {
                return ['error' => 'Unparseable available_from: ' . $e->getMessage()];
            }
            $quest->setAvailableFrom($opensAt);
            $changed['available_from'] = $opensAt->format(\DateTimeInterface::ATOM);
        }

        if ($available_to !== null) {
            // "never" clears the end date. Spelled as a word rather than as an empty
            // string, because an empty string is what a mis-wired caller sends by
            // accident and re-opening a retired quest should never be accidental.
            if (strtolower(trim($available_to)) === 'never') {
                $quest->setAvailableTo(null);
                $changed['available_to'] = null;
            } else {
                try {
                    $closesAt = new \DateTime($available_to);
                } catch (\Exception $e) {
                    return ['error' => 'Unparseable available_to: ' . $e->getMessage()];
                }
                $quest->setAvailableTo($closesAt);
                $changed['available_to'] = $closesAt->format(\DateTimeInterface::ATOM);
            }
        }

        if ($points !== null) {
            if ($points < 0) {
                return ['error' => 'points must be zero or positive.'];
            }
            $quest->setPoints($points);
            $changed['points'] = $points;
        }

        if ($description !== null) {
            if (trim($description) === '') {
                return ['error' => 'description cannot be blank.'];
            }
            $quest->setDescription($description);
            $changed['description'] = $description;
        }

        if ($estimated_duration !== null) {
            if ($estimated_duration <= 0) {
                return ['error' => 'estimated_duration must be a positive number of minutes.'];
            }
            $quest->setEstimatedDuration($estimated_duration);
            $changed['estimated_duration'] = $estimated_duration;
        }

        // IP-145. The one field you actually want to change on a quest somebody has already
        // run: `lab_quest_write` replaces the step rows their completions point at, and the
        // FK on quest_step_completions.step_id has no ON DELETE clause, so such a write is
        // refused by the database rather than silently destructive. Re-scoping has to happen
        // here instead.
        //
        // Recorded in `$changed` like every other field. Without that the caller is told
        // "updated" with the audience absent from the list, which reads as "already set"
        // rather than "not applied" — and that is exactly how this shipped once already.
        if ($audience !== null) {
            $quest->setAudience($audience);
            $changed['audience'] = $quest->getAudience();
        }

        if ($changed === []) {
            return ['error' => 'Nothing to change. Pass at least one field.'];
        }

        $this->flushOrExplain(
            sprintf('Updating quest "%s"', $name),
            'A rename onto a name another quest already holds is the usual cause: every read '
            . 'here is findOneBy(name), so duplicates are refused rather than made ambiguous.',
        );

        return [
            // The name as it stands after the call. A receipt that echoed the lookup name would
            // report the old one on the single call where the name is what changed.
            'updated' => $quest->getName(),
            'changed' => $changed,
            'status' => self::describeWindow($quest),
            'note' => 'Steps, enrolments and step completions untouched.',
        ];
    }

    /**
     * Where a quest stands relative to now, as one word.
     *
     * `available_from` / `available_to` are two timestamps a reader has to compare
     * against the clock in their head before they know whether anybody can run the
     * thing. That comparison is the question, so the answer travels with the data.
     */
    private static function describeWindow(Quest $quest): string
    {
        // The rule lives in MarkerService since IP-157: the drift verdicts count only live
        // quests, and two copies of "is this on?" would eventually disagree about one evening.
        return MarkerService::questStatus($quest, new \DateTimeImmutable());
    }

    /**
     * Every scan marker the current quests ask for.
     *
     * Derived, never stored: a marker exists because a step asks for it. That is what keeps the
     * printed sheet and the quests from drifting apart.
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_markers',
        description: 'List every scan marker the current quests require, with the quests that use each and its render URL.',
    )]
    public function markerList(): array
    {
        return ['markers' => array_map(static function (array $m): array {
            $m['svg_url'] = '/api/lab/markers/' . rawurlencode($m['value']) . '.svg';
            $m['print_url'] = '/admin/print/placements';

            return $m;
        }, $this->markers->markers())];
    }

    /**
     * Render a marker as SVG.
     *
     * Renders any string, including one no quest uses yet — authoring a quest and printing its
     * markers otherwise become a chicken-and-egg problem.
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_marker_svg',
        description: 'Render a scan marker as an SVG for a given payload string. The payload must equal the step\'s expected_value exactly.',
    )]
    public function markerSvg(string $value): array
    {
        return [
            'value' => $value,
            'known_to_a_quest' => $this->markers->isKnown($value),
            'svg' => $this->markers->svg($value),
        ];
    }

    // ── IP-157: the placement mirror ─────────────────────────────────────────────────────────

    /**
     * Replace one floor of the placement mirror.
     *
     * The payload is the definition of the floor, so replace-all rather than merge: a card that
     * left PostGIS leaves the mirror, instead of lingering with a stale room. The whole floor is
     * deleted and rewritten in ONE transaction, and every row of the new set carries the same
     * fresh `sync_id`, so a half-applied import is impossible rather than merely unlikely.
     *
     * Validation runs to completion before anything is touched: an invalid payload returns every
     * violation and leaves the previous mirror in place.
     *
     * @param list<array{key: string, kind: string, room?: ?string, x_m: float, y_m: float, z_cm?: ?float, provenance?: ?string, source_updated_at?: ?string}> $placements
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_placements_write',
        description: <<<'TXT'
            Replace every mirrored placement of one floor with the given set, in one transaction.

            Produce the argument object with
                uv run monad-knowledge lab placements-export --floor fiit-ground-0
            which reads the marker cards and fleet nodes out of PostGIS. This backend cannot see
            PostGIS (its role is refused access on purpose), so the mirror is how the board and
            the quest builder learn where a card or node stands. Hand-editing the payload is
            possible and pointless: the next export overwrites it.

            placements is a list of {key, kind, room, x_m, y_m, z_cm, provenance,
            source_updated_at}. key is the card code (MONAD-FP-07) or node hostname (monad03);
            kind is card|node; room may be null (a point PostGIS assigns to no cell is still
            listed, in the stale hue); z_cm, provenance and source_updated_at may be null.

            Keys must be unique per floor case-insensitively, because a scan is matched
            case-insensitively and two rows that differ by case would be one card twice.

            Returns the counts, the keys without a room, the new synced_at, and the drift report
            (matched / spare / mismatch / historical) against the live quests — the same verdicts
            the placement board shows and `lab quest-check` prints.
            TXT,
    )]
    public function placementsWrite(
        string $floor,
        string $layer_cards,
        string $layer_nodes,
        array $placements,
    ): array {
        $floor = trim($floor);
        $violations = [];
        if ($floor === '') {
            $violations[] = 'floor must not be empty.';
        }
        if (trim($layer_cards) === '') {
            $violations[] = 'layer_cards must not be empty.';
        }
        if (trim($layer_nodes) === '') {
            $violations[] = 'layer_nodes must not be empty.';
        }
        if (!array_is_list($placements)) {
            $violations[] = 'placements must be a list.';
            $placements = [];
        }

        $isNumber = static fn (mixed $v): bool => (is_int($v) || is_float($v)) && !is_bool($v);
        $seen = [];
        /** @var list<array<string, mixed>> $clean */
        $clean = [];

        foreach ($placements as $i => $p) {
            if (!is_array($p)) {
                $violations[] = sprintf('placements[%d] is not an object.', $i);
                continue;
            }
            $key = trim((string) ($p['key'] ?? ''));
            $kind = (string) ($p['kind'] ?? '');
            $room = $p['room'] ?? null;
            $provenance = $p['provenance'] ?? null;
            $sourceUpdatedAt = $p['source_updated_at'] ?? null;

            if ($key === '') {
                $violations[] = sprintf('placements[%d]: key must not be empty.', $i);
            } elseif (isset($seen[strtolower($key)])) {
                $violations[] = sprintf(
                    'placements[%d]: key "%s" repeats "%s" (keys are unique per floor, case-insensitively).',
                    $i,
                    $key,
                    $seen[strtolower($key)],
                );
            } else {
                $seen[strtolower($key)] = $key;
            }
            if (!in_array($kind, LabPlacement::KINDS, true)) {
                $violations[] = sprintf('placements[%d] (%s): kind must be card or node, "%s" given.', $i, $key, $kind);
            }
            if (!$isNumber($p['x_m'] ?? null) || !$isNumber($p['y_m'] ?? null)) {
                $violations[] = sprintf('placements[%d] (%s): x_m and y_m must be numbers in metres.', $i, $key);
            }
            if (array_key_exists('z_cm', $p) && $p['z_cm'] !== null && !$isNumber($p['z_cm'])) {
                $violations[] = sprintf('placements[%d] (%s): z_cm must be a number or null.', $i, $key);
            }
            if ($room !== null && !is_string($room)) {
                $violations[] = sprintf('placements[%d] (%s): room must be a string or null.', $i, $key);
            }
            if ($provenance !== null && !is_string($provenance)) {
                $violations[] = sprintf('placements[%d] (%s): provenance must be a string or null.', $i, $key);
            }
            $stamp = null;
            if ($sourceUpdatedAt !== null) {
                try {
                    $stamp = is_string($sourceUpdatedAt) ? new \DateTimeImmutable($sourceUpdatedAt) : null;
                } catch (\Exception) {
                    $stamp = null;
                }
                if ($stamp === null) {
                    $violations[] = sprintf('placements[%d] (%s): source_updated_at must be an ISO 8601 timestamp or null.', $i, $key);
                }
            }

            $clean[] = [
                'key' => $key,
                'kind' => $kind,
                'room' => is_string($room) && trim($room) !== '' ? trim($room) : null,
                'x_m' => (float) ($p['x_m'] ?? 0),
                'y_m' => (float) ($p['y_m'] ?? 0),
                'z_cm' => isset($p['z_cm']) && $isNumber($p['z_cm']) ? (float) $p['z_cm'] : null,
                'provenance' => is_string($provenance) && trim($provenance) !== '' ? trim($provenance) : null,
                'source_updated_at' => $stamp,
            ];
        }

        if ($violations !== []) {
            return [
                'error' => sprintf('%d violation(s); the mirror for "%s" is unchanged.', count($violations), $floor),
                'violations' => $violations,
            ];
        }

        $syncId = Uuid::v4();
        $syncedAt = new \DateTimeImmutable();
        /** @var LabPlacementRepository $repository */
        $repository = $this->entityManager->getRepository(LabPlacement::class);

        // Guarded OUTSIDE the transaction so the delete, the inserts and the rollback are all
        // covered: a mirror that half-replaced a floor and reported nothing is the failure
        // this has to be able to describe.
        try {
            $this->entityManager->wrapInTransaction(function () use ($repository, $floor, $layer_cards, $layer_nodes, $clean, $syncId, $syncedAt): void {
                // The DELETE reaches the database inside this transaction, before the INSERTs
                // of the same flush: (floor, key) is unique and Doctrine emits inserts first
                // otherwise.
                $repository->deleteFloor($floor);
                foreach ($clean as $row) {
                    $placement = new LabPlacement(
                        $row['key'],
                        $row['kind'],
                        $floor,
                        $row['kind'] === LabPlacement::KIND_CARD ? trim($layer_cards) : trim($layer_nodes),
                        $row['x_m'],
                        $row['y_m'],
                        $syncId,
                        $syncedAt,
                    );
                    $placement->setRoom($row['room'])
                        ->setZCm($row['z_cm'])
                        ->setProvenance($row['provenance'])
                        ->setSourceUpdatedAt($row['source_updated_at']);
                    $this->entityManager->persist($placement);
                }
                $this->entityManager->flush();
            });
        } catch (\Throwable $e) {
            throw $this->explain(
                $e,
                sprintf('Writing the placement mirror for floor "%s"', $floor),
                'The whole floor is replaced in one transaction, so the mirror is unchanged. '
                . 'A duplicate key in the payload is the usual cause: (floor, key) is unique.',
            );
        }

        $cards = array_values(array_filter($clean, static fn (array $r): bool => $r['kind'] === LabPlacement::KIND_CARD));
        $nodes = array_values(array_filter($clean, static fn (array $r): bool => $r['kind'] === LabPlacement::KIND_NODE));
        $withoutRoom = array_values(array_map(
            static fn (array $r): string => $r['key'],
            array_filter($clean, static fn (array $r): bool => $r['room'] === null),
        ));

        return [
            'floor' => $floor,
            'layer_cards' => trim($layer_cards),
            'layer_nodes' => trim($layer_nodes),
            'cards' => count($cards),
            'nodes' => count($nodes),
            'without_room' => $withoutRoom,
            'synced_at' => $syncedAt->format(\DateTimeInterface::ATOM),
            'sync_id' => $syncId->toRfc4122(),
            'drift' => self::driftForWire($this->markers->driftReport($floor)),
        ];
    }

    /**
     * The mirror of one floor plus its drift, for a session that wants to check sync without
     * opening the admin.
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_placements_read',
        description: <<<'TXT'
            Read the placement mirror of one floor: every mirrored card and node with room,
            coordinates, provenance and sync stamps, plus the drift report against the live
            quests (matched / spare / mismatch / historical).

            An empty `placements` with `synced_at: null` means the floor has never been
            mirrored: run `uv run monad-knowledge lab placements-export --floor <floor>` and
            pass its output to lab_placements_write.
            TXT,
    )]
    public function placementsRead(string $floor): array
    {
        $floor = trim($floor);
        /** @var LabPlacementRepository $repository */
        $repository = $this->entityManager->getRepository(LabPlacement::class);
        $rows = $repository->findByFloor($floor);

        $layers = ['card' => null, 'node' => null];
        $syncIds = [];
        $syncedAt = null;
        foreach ($rows as $row) {
            $layers[$row->getKind()] ??= $row->getLayer();
            $syncIds[$row->getSyncId()->toRfc4122()] = true;
            if ($syncedAt === null || $row->getSyncedAt() > $syncedAt) {
                $syncedAt = $row->getSyncedAt();
            }
        }

        $out = [
            'floor' => $floor,
            'layer_cards' => $layers['card'],
            'layer_nodes' => $layers['node'],
            'cards' => count(array_filter($rows, static fn (LabPlacement $p): bool => $p->getKind() === LabPlacement::KIND_CARD)),
            'nodes' => count(array_filter($rows, static fn (LabPlacement $p): bool => $p->getKind() === LabPlacement::KIND_NODE)),
            'synced_at' => $syncedAt?->format(\DateTimeInterface::ATOM),
            // More than one id on a floor would mean a sync that half-applied. The write is
            // transactional so it should never happen; reported so it can be seen if it does.
            'sync_ids' => array_keys($syncIds),
            'known_floors' => $repository->floors(),
            'placements' => array_map(static fn (LabPlacement $p): array => [
                'key' => $p->getKey(),
                'kind' => $p->getKind(),
                'layer' => $p->getLayer(),
                'room' => $p->getRoom(),
                'x_m' => $p->getXM(),
                'y_m' => $p->getYM(),
                'z_cm' => $p->getZCm(),
                'provenance' => $p->getProvenance(),
                'source_updated_at' => $p->getSourceUpdatedAt()?->format(\DateTimeInterface::ATOM),
                'synced_at' => $p->getSyncedAt()->format(\DateTimeInterface::ATOM),
            ], $rows),
            'drift' => self::driftForWire($this->markers->driftReport($floor)),
        ];
        if ($rows === []) {
            $out['note'] = sprintf(
                'Floor "%s" has never been mirrored. Run `uv run monad-knowledge lab placements-export --floor %s` and pass the output to lab_placements_write.',
                $floor,
                $floor,
            );
        }

        return $out;
    }

    /**
     * The drift report with its instant serialised and the counts up front.
     *
     * @param array{matched: list<array<string, mixed>>, spare: list<array<string, mixed>>, mismatch: list<array<string, mixed>>, historical: list<array<string, mixed>>, synced_at: ?\DateTimeImmutable} $drift
     * @return array<string, mixed>
     */
    private static function driftForWire(array $drift): array
    {
        return [
            'summary' => [
                'matched' => count($drift['matched']),
                'spare' => count($drift['spare']),
                'mismatch' => count($drift['mismatch']),
                'historical' => count($drift['historical']),
            ],
            'matched' => $drift['matched'],
            'spare' => $drift['spare'],
            'mismatch' => $drift['mismatch'],
            'historical' => $drift['historical'],
            'synced_at' => $drift['synced_at']?->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @return array<string, mixed> */
    #[McpTool(
        name: 'lab_bundle_read',
        description: 'The lab bundle exactly as GET /api/lab/config serves it to the handsets.',
    )]
    public function bundleRead(): array
    {
        return $this->labConfig->bundle();
    }

    /** @return array<string, mixed> */
    #[McpTool(
        name: 'lab_session_tally',
        description: 'Live ground-truth tally for one lab session: per-zone and room-level counts, plus E3 conflicts.',
    )]
    public function sessionTally(string $lab_session_id): array
    {
        return $this->groundTruth->aggregate($lab_session_id);
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_session_references',
        description: 'IP-162: the evidence seal attempts and the sweep reference receipts of one recording session, '
            . 'each with its disposition (pending | verified | invalid | conflict) and reason codes. '
            . 'A read of the register, never a count: what the phone recorded lives in the uploaded events.',
    )]
    public function sessionReferences(string $recording_session_id): array
    {
        $id = \App\Service\LabSessionRegister::sanitize($recording_session_id);
        $manifests = $this->entityManager->getRepository(\App\Entity\LabEvidenceManifest::class);
        $receipts = $this->entityManager->getRepository(\App\Entity\LabReferenceReceipt::class);
        $session = $this->entityManager->getRepository(\App\Entity\LabSession::class)->find($id);
        $accepted = $manifests->findOneBy(['recordingSessionId' => $id, 'state' => \App\Entity\LabEvidenceManifest::STATE_ACCEPTED]);

        return [
            'recording_session_id' => $id,
            'known' => $session !== null,
            'complete' => $session?->isComplete() ?? false,
            // Out of the study when the recording or its enrollment is quarantined (lab_runs rule).
            'quarantined' => ($session?->isQuarantined() ?? false) || ($session?->getEnrollment()?->isQuarantined() ?? false),
            'sealed' => $accepted !== null,
            'accepted_manifest_sha256' => $accepted?->getManifestSha256(),
            'seal_attempts' => array_map(
                static fn ($m) => $m->toReceipt(),
                $manifests->findBy(['recordingSessionId' => $id], ['receivedAt' => 'DESC']),
            ),
            'references' => array_map(
                static fn ($r) => $r->toReceipt(),
                $receipts->findBy(['recordingSessionId' => $id], ['receivedAt' => 'ASC']),
            ),
        ];
    }

    /**
     * The recording-session register, newest first: which run uploaded what, for which quest, and
     * whether its evidence is sealed. The ids it returns are what lab_session_references and the
     * monad-knowledge reference tools take.
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_runs',
        description: 'Recording sessions the app uploaded (the lab_sessions register), newest first: '
            . 'recording_session_id, participant, quest, enrollment, start/end on the phone wall clock, '
            . 'completed_at, interrupted reason, whether an evidence manifest is sealed, and how many sweep '
            . 'receipts exist. Filter by quest name and by first upload on or after `since` (YYYY-MM-DD, '
            . 'Europe/Bratislava). A register read, never a count: the counts live in the uploaded events '
            . '(monad-knowledge lab_counting_runs / lab_reference_inspect). QUARANTINE: a run whose '
            . 'recording or whose enrollment an operator quarantined is out of the study and is left out '
            . 'by default; `quarantined_hidden` says how many. `include_quarantined: true` returns them '
            . 'too, each with `quarantine` {at, reason, by: recording|enrollment}. NOTES: `notes` lists the '
            . 'operator notes of the recording and of its run, newest first (lab_run_note adds one).',
    )]
    public function runs(?string $quest = null, ?string $since = null, int $limit = 100, bool $include_quarantined = false): array
    {
        $where = [];
        $params = ['n' => max(1, min($limit, 500))];
        if ($quest !== null && $quest !== '') {
            $where[] = 'q.name = :quest';
            $params['quest'] = $quest;
        }
        if ($since !== null && $since !== '') {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $since, new \DateTimeZone('Europe/Bratislava'));
            if ($day === false) {
                return ['error' => sprintf('since must be YYYY-MM-DD, got "%s".', $since)];
            }
            $where[] = 's.first_artefact_at >= :since';
            $params['since'] = $day->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        // A run is out of the study when its recording OR its enrollment is quarantined.
        $from = ' FROM lab_sessions s LEFT JOIN quests q ON q.id = s.quest_id'
            . ' LEFT JOIN quest_enrollments e ON e.id = s.enrollment_id';
        $quarantined = '(s.quarantined_at IS NOT NULL OR e.quarantined_at IS NOT NULL)';
        $connection = $this->entityManager->getConnection();
        $hidden = 0;
        if (!$include_quarantined) {
            $countParams = $params;
            unset($countParams['n']);
            $hidden = (int) $connection->fetchOne(
                'SELECT COUNT(*)' . $from . ' WHERE ' . implode(' AND ', [...$where, $quarantined]),
                $countParams,
            );
            $where[] = 'NOT ' . $quarantined;
        }
        $sql = 'SELECT s.id, s.participant_id, q.name AS quest, s.enrollment_id, s.started_wall_ms, s.ended_wall_ms,'
            . ' s.first_artefact_at, s.completed_at, s.interrupted_reason,'
            . ' s.quarantined_at AS s_q_at, s.quarantine_reason AS s_q_reason,'
            . ' e.quarantined_at AS e_q_at, e.quarantine_reason AS e_q_reason,'
            . ' EXISTS (SELECT 1 FROM lab_evidence_manifests m WHERE m.recording_session_id = s.id'
            . "   AND m.state = 'accepted') AS sealed,"
            . ' (SELECT COUNT(*) FROM lab_reference_receipts r WHERE r.recording_session_id = s.id) AS receipts'
            . $from
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY s.first_artefact_at DESC LIMIT :n';
        $rows = $connection->fetchAllAssociative($sql, $params, ['n' => \Doctrine\DBAL\ParameterType::INTEGER]);
        $iso = static fn ($ms): ?string => $ms === null ? null
            : (new \DateTimeImmutable('@' . intdiv((int) $ms, 1000)))->format(\DateTimeInterface::ATOM);
        // The recording's own flag first: it is the more specific statement.
        $quarantine = static fn (array $r): ?array => match (true) {
            $r['s_q_at'] !== null => ['at' => $r['s_q_at'], 'reason' => $r['s_q_reason'], 'by' => 'recording'],
            $r['e_q_at'] !== null => ['at' => $r['e_q_at'], 'reason' => $r['e_q_reason'], 'by' => 'enrollment'],
            default => null,
        };

        // Operator notes (2026-12-11), one query: the recording's own and its run's, newest first.
        $notes = $this->runNotes->grouped(
            array_values(array_filter(array_column($rows, 'enrollment_id'))),
            array_column($rows, 'id'),
        );
        $notesFor = static function (array $r) use ($notes): array {
            $all = [...($notes[$r['id']] ?? []), ...($r['enrollment_id'] !== null ? ($notes[$r['enrollment_id']] ?? []) : [])];
            usort($all, static fn (array $a, array $b) => strcmp($b['at'], $a['at']));

            return $all;
        };

        return [
            'quarantined_hidden' => $hidden,
            'runs' => array_map(static fn (array $r): array => [
                'recording_session_id' => $r['id'],
                'source' => sprintf('app:%s/%s', $r['participant_id'], $r['id']),
                'quest' => $r['quest'],
                'enrollment_id' => $r['enrollment_id'],
                'started_at' => $iso($r['started_wall_ms']),
                'ended_at' => $iso($r['ended_wall_ms']),
                'first_artefact_at' => $r['first_artefact_at'],
                'completed_at' => $r['completed_at'],
                'interrupted_reason' => $r['interrupted_reason'],
                'sealed' => (bool) $r['sealed'],
                'sweep_receipts' => (int) $r['receipts'],
                'quarantine' => $quarantine($r),
                'notes' => $notesFor($r),
            ], $rows),
            'count' => count($rows),
        ];
    }

    /**
     * The live runs (one per step completion of a `live` step), newest first.
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_live_runs',
        description: 'Live-step runs (quest_live_runs), newest first: run_id, engine, quest, enrollment_id, '
            . 'the recording sessions of that enrollment, created/updated (UTC), done, phase and event counts '
            . 'per origin. Filter by engine (e.g. radio_hunt), quest name and `since` (YYYY-MM-DD, '
            . 'Europe/Bratislava, on created_at). Read the timeline with lab_live_events. Quarantined '
            . 'enrollments are left out unless include_quarantined is true.',
    )]
    public function liveRuns(
        ?string $engine = null,
        ?string $quest = null,
        ?string $since = null,
        int $limit = 100,
        bool $include_quarantined = false,
    ): array {
        $where = [];
        $params = ['n' => max(1, min($limit, 500))];
        if ($engine !== null && $engine !== '') {
            $where[] = 'r.engine = :engine';
            $params['engine'] = $engine;
        }
        if ($quest !== null && $quest !== '') {
            $where[] = 'q.name = :quest';
            $params['quest'] = $quest;
        }
        if ($since !== null && $since !== '') {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $since, new \DateTimeZone('Europe/Bratislava'));
            if ($day === false) {
                return ['error' => sprintf('since must be YYYY-MM-DD, got "%s".', $since)];
            }
            $where[] = 'r.created_at >= :since';
            $params['since'] = $day->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        }
        if (!$include_quarantined) {
            $where[] = 'e.quarantined_at IS NULL';
        }
        $sql = <<<'SQL'
            SELECT r.id, r.engine, r.done, r.state->>'phase' AS phase, q.name AS quest, e.id AS enrollment_id,
                   to_char(r.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.MS"Z"') AS created_at,
                   to_char(r.updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.MS"Z"') AS updated_at,
                   (SELECT COUNT(*) FROM quest_live_events v WHERE v.run_id = r.id AND v.origin = 'phone') AS phone_events,
                   (SELECT COUNT(*) FROM quest_live_events v WHERE v.run_id = r.id AND v.origin = 'engine') AS engine_events,
                   (SELECT COALESCE(json_agg(s.id ORDER BY s.first_artefact_at), '[]') FROM lab_sessions s
                     WHERE s.enrollment_id = e.id) AS recordings
            FROM quest_live_runs r
            JOIN quest_step_completions c ON c.id = r.step_completion_id
            JOIN quest_enrollments e ON e.id = c.enrollment_id
            JOIN quests q ON q.id = e.quest_id
            SQL;
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            $sql . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY r.created_at DESC LIMIT :n',
            $params,
            ['n' => \Doctrine\DBAL\ParameterType::INTEGER],
        );

        return [
            'runs' => array_map(static fn (array $r): array => [
                'run_id' => $r['id'],
                'engine' => $r['engine'],
                'quest' => $r['quest'],
                'enrollment_id' => $r['enrollment_id'],
                'recording_session_ids' => json_decode((string) $r['recordings'], true),
                'created_at' => $r['created_at'],
                'updated_at' => $r['updated_at'],
                'done' => (bool) $r['done'],
                'phase' => $r['phase'],
                'phone_events' => (int) $r['phone_events'],
                'engine_events' => (int) $r['engine_events'],
            ], $rows),
            'count' => count($rows),
        ];
    }

    /**
     * The append-only timeline of one live run: what the phone sent and what the engine decided.
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'lab_live_events',
        description: 'Timeline of one live run (quest_live_events), oldest first. Name the run by run_id, or by '
            . 'enrollment_id or recording_session_id (every live run of that enrollment). Each event: origin '
            . '(phone|engine), kind, payload, client_wall_ms (phone clock, phone events only), at (server '
            . 'receipt, UTC) and t (unix seconds of at). radio_hunt engine kinds: assigned, hint (every 2 s: '
            . 'nodes, measure, closeness, in_zone, trend, position [x, y] in floor metres), scan_found, '
            . 'scan_wrong (a known position), scan_unknown, skipped, finished. `kinds` is a comma list that '
            . 'keeps only those kinds; `exclude_kinds` drops kinds (e.g. answer, when count answers must stay '
            . 'unread). include_state adds the run\'s final engine state, which can hold count answers.',
    )]
    public function liveEvents(
        ?string $run_id = null,
        ?string $enrollment_id = null,
        ?string $recording_session_id = null,
        ?string $kinds = null,
        ?string $exclude_kinds = null,
        int $limit = 5000,
        bool $include_state = false,
    ): array {
        $connection = $this->entityManager->getConnection();
        $named = array_filter(['run_id' => $run_id, 'enrollment_id' => $enrollment_id, 'recording_session_id' => $recording_session_id]);
        if (count($named) !== 1) {
            return ['error' => 'Name exactly one of run_id, enrollment_id, recording_session_id.'];
        }
        foreach ($named as $field => $value) {
            if ($field !== 'recording_session_id' && !Uuid::isValid((string) $value)) {
                return ['error' => sprintf('%s must be a UUID, got "%s".', $field, $value)];
            }
        }
        if ($recording_session_id !== null) {
            $enrollment_id = $connection->fetchOne(
                'SELECT enrollment_id FROM lab_sessions WHERE id = :id',
                ['id' => \App\Service\LabSessionRegister::sanitize($recording_session_id)],
            ) ?: null;
            if ($enrollment_id === null) {
                return ['error' => sprintf('No enrollment is recorded for recording session "%s".', $recording_session_id)];
            }
        }
        $runs = $connection->fetchAllAssociative(
            'SELECT r.id, r.engine, r.done, r.state, c.enrollment_id FROM quest_live_runs r'
            . ' JOIN quest_step_completions c ON c.id = r.step_completion_id'
            . ($run_id !== null ? ' WHERE r.id = :id' : ' WHERE c.enrollment_id = :id')
            . ' ORDER BY r.created_at',
            ['id' => $run_id ?? $enrollment_id],
        );
        $split = static fn (?string $list): array => array_values(array_filter(array_map('trim', explode(',', (string) $list))));
        $keep = $split($kinds);
        $drop = $split($exclude_kinds);
        $cap = max(1, min($limit, 20000));

        $out = [];
        foreach ($runs as $run) {
            $where = ['run_id = :run'];
            $params = ['run' => $run['id'], 'n' => $cap];
            $types = ['n' => \Doctrine\DBAL\ParameterType::INTEGER];
            if ($keep !== []) {
                $where[] = 'kind IN (:keep)';
                $params['keep'] = $keep;
                $types['keep'] = \Doctrine\DBAL\ArrayParameterType::STRING;
            }
            if ($drop !== []) {
                $where[] = 'kind NOT IN (:drop)';
                $params['drop'] = $drop;
                $types['drop'] = \Doctrine\DBAL\ArrayParameterType::STRING;
            }
            $total = (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM quest_live_events WHERE ' . implode(' AND ', $where),
                array_diff_key($params, ['n' => true]),
                array_diff_key($types, ['n' => true]),
            );
            $events = $connection->fetchAllAssociative(
                "SELECT origin, kind, payload, client_wall_ms,"
                . " to_char(at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.MS\"Z\"') AS at,"
                . ' EXTRACT(EPOCH FROM at)::float8 AS t'
                . ' FROM quest_live_events WHERE ' . implode(' AND ', $where) . ' ORDER BY id LIMIT :n',
                $params,
                $types,
            );
            $entry = [
                'run_id' => $run['id'],
                'engine' => $run['engine'],
                'enrollment_id' => $run['enrollment_id'],
                'done' => (bool) $run['done'],
                'events_matching' => $total,
                'truncated' => $total > count($events),
                'events' => array_map(static fn (array $e): array => [
                    'origin' => $e['origin'],
                    'kind' => $e['kind'],
                    'payload' => json_decode((string) $e['payload'], true),
                    'client_wall_ms' => $e['client_wall_ms'] === null ? null : (int) $e['client_wall_ms'],
                    'at' => $e['at'],
                    't' => (float) $e['t'],
                ], $events),
            ];
            if ($include_state) {
                $entry['state'] = json_decode((string) $run['state'], true);
            }
            $out[] = $entry;
        }

        return ['runs' => $out, 'count' => count($out)];
    }
}
