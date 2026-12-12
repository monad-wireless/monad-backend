<?php

namespace App\Mcp;

use App\Admin\RunControl;
use App\Entity\LabSession;
use App\Entity\QuestEnrollment;
use App\Entity\RunNote;
use App\Entity\User;
use App\Enum\QuestEnrollmentStatus;
use App\Repository\RunNoteRepository;
use App\Service\LabSessionRegister;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Uid\Uuid;

/**
 * Run state, study membership and operator notes over MCP (2026-12-11): the same writes the
 * console makes, through the same App\Admin\RunControl, so the rules cannot differ. The author of
 * every note is the HTTP Basic account the MCP client signed in with.
 *
 * A run is an enrollment (`enrollment_id`, a UUID); a recording is a recording session
 * (`recording_session_id`, as lab_runs returns it). Quarantine and notes take either one. Nothing
 * here deletes, and nothing changes what a phone recorded.
 */
class RunTools
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RunControl $control,
        private readonly RunNoteRepository $notes,
        private readonly Security $security,
    ) {
    }

    /** @return array<string, mixed> */
    #[McpTool(
        name: 'lab_run_read',
        description: <<<'TXT'
            One run (enrollment): quest, state, when it started, whether the server received its
            completion, points, node, handset, study membership (quarantine) and the operator notes
            newest first. Use it before lab_run_status: "completed" is only allowed when
            completion_received_at is set.
            TXT,
    )]
    public function read(string $enrollment_id): array
    {
        $run = $this->run($enrollment_id);
        if (is_string($run)) {
            return ['error' => $run];
        }

        return $this->describe($run);
    }

    /** @return array<string, mixed> */
    #[McpTool(
        name: 'lab_run_status',
        description: <<<'TXT'
            Set a run's state: in_progress, completed, failed or abandoned. Only the state moves;
            the steps and timestamps the phone sent never change. "completed" is refused when the
            server never received a completion. Completing a run that has no award gives it the
            quest's points. `note` (optional) is appended to the automatic state note, e.g. why.
            Returns the run as lab_run_read does, or {error}.
            TXT,
    )]
    public function status(string $enrollment_id, string $status, ?string $note = null): array
    {
        $run = $this->run($enrollment_id);
        if (is_string($run)) {
            return ['error' => $run];
        }
        $to = QuestEnrollmentStatus::tryFrom($status);
        if ($to === null) {
            return ['error' => sprintf('status must be one of %s.', implode(', ', array_map(static fn ($s) => $s->value, QuestEnrollmentStatus::cases())))];
        }

        return $this->answer($this->control->changeStatus($run, $to, $this->author(), 'mcp', $note), $enrollment_id, null);
    }

    /** @return array<string, mixed> */
    #[McpTool(
        name: 'lab_run_quarantine',
        description: <<<'TXT'
            Take a run (enrollment_id) or a recording (recording_session_id) out of the study.
            Give exactly one id. `reason` is required and becomes the first quarantine note; it is
            what lab_runs reports. Nothing recorded changes. A recording is also out of the study
            when its run is quarantined. Refused when already quarantined.
            TXT,
    )]
    public function quarantine(string $reason, ?string $enrollment_id = null, ?string $recording_session_id = null): array
    {
        return $this->onSubject($enrollment_id, $recording_session_id,
            fn (QuestEnrollment $run) => $this->control->quarantineRun($run, $reason, $this->author(), 'mcp'),
            fn (string $rec) => $this->control->quarantineRecording($rec, $reason, $this->author(), 'mcp'));
    }

    /** @return array<string, mixed> */
    #[McpTool(
        name: 'lab_run_release',
        description: <<<'TXT'
            Release a quarantined run (enrollment_id) or recording (recording_session_id) back into
            the study. Give exactly one id. The release note keeps the old reason, so the history
            survives; `note` (optional) says why it came back.
            TXT,
    )]
    public function release(?string $enrollment_id = null, ?string $recording_session_id = null, ?string $note = null): array
    {
        return $this->onSubject($enrollment_id, $recording_session_id,
            fn (QuestEnrollment $run) => $this->control->releaseRun($run, $this->author(), 'mcp', $note),
            fn (string $rec) => $this->control->releaseRecording($rec, $this->author(), 'mcp', $note));
    }

    /** @return array<string, mixed> */
    #[McpTool(
        name: 'lab_run_note',
        description: <<<'TXT'
            Append an operator note to a run (enrollment_id) or a recording (recording_session_id),
            e.g. "phone left on the desk for 3 min" or "participant walked with a friend". Give
            exactly one id. Notes are append-only (no edit, no delete), at most 2000 characters,
            and show in the console and in lab_runs.
            TXT,
    )]
    public function note(string $text, ?string $enrollment_id = null, ?string $recording_session_id = null): array
    {
        return $this->onSubject($enrollment_id, $recording_session_id,
            fn (QuestEnrollment $run) => $this->control->noteRun($run, $text, $this->author(), 'mcp'),
            fn (string $rec) => $this->control->noteRecording($rec, $text, $this->author(), 'mcp'));
    }

    /** @return array<string, mixed> */
    #[McpTool(
        name: 'lab_run_notes',
        description: 'The operator notes of one run (enrollment_id) or one recording (recording_session_id), newest first: '
            . 'kind (note | quarantine | release | state), text, author, source (console | classic | mcp), at (UTC).',
    )]
    public function notes(?string $enrollment_id = null, ?string $recording_session_id = null): array
    {
        if (($enrollment_id === null) === ($recording_session_id === null)) {
            return ['error' => 'Give exactly one of enrollment_id or recording_session_id.'];
        }
        if ($enrollment_id !== null) {
            $run = $this->run($enrollment_id);

            return is_string($run) ? ['error' => $run] : ['notes' => array_map(static fn (RunNote $n) => $n->toArray(), $this->notes->forRun($run))];
        }
        $rec = $this->em->find(LabSession::class, LabSessionRegister::sanitize((string) $recording_session_id));

        return $rec instanceof LabSession
            ? ['notes' => array_map(static fn (RunNote $n) => $n->toArray(), $this->notes->forRecording($rec))]
            : ['error' => 'No recording session with that id.'];
    }

    /**
     * @param callable(QuestEnrollment): array{level: string, message: string} $onRun
     * @param callable(string): array{level: string, message: string} $onRecording
     * @return array<string, mixed>
     */
    private function onSubject(?string $enrollmentId, ?string $recordingId, callable $onRun, callable $onRecording): array
    {
        if (($enrollmentId === null || $enrollmentId === '') === ($recordingId === null || $recordingId === '')) {
            return ['error' => 'Give exactly one of enrollment_id or recording_session_id.'];
        }
        if ($enrollmentId !== null && $enrollmentId !== '') {
            $run = $this->run($enrollmentId);

            return is_string($run) ? ['error' => $run] : $this->answer($onRun($run), $enrollmentId, null);
        }
        $id = LabSessionRegister::sanitize((string) $recordingId);
        if (!$this->em->find(LabSession::class, $id) instanceof LabSession) {
            return ['error' => 'No recording session with that id.'];
        }

        return $this->answer($onRecording($id), null, $id);
    }

    /**
     * @param array{level: string, message: string} $result
     * @return array<string, mixed>
     */
    private function answer(array $result, ?string $runId, ?string $recordingId): array
    {
        if ($result['level'] !== 'success') {
            return ['error' => $result['message']];
        }
        $this->em->clear();
        if ($runId !== null) {
            $run = $this->run($runId);

            return ['ok' => $result['message']] + (is_string($run) ? [] : $this->describe($run));
        }
        $rec = $this->em->find(LabSession::class, (string) $recordingId);

        return [
            'ok' => $result['message'],
            'recording_session_id' => $recordingId,
            'quarantine' => $rec instanceof LabSession && $rec->isQuarantined() ? ['at' => $rec->getQuarantinedAt()?->format(DATE_ATOM), 'reason' => $rec->getQuarantineReason()] : null,
            'notes' => $rec instanceof LabSession ? array_map(static fn (RunNote $n) => $n->toArray(), $this->notes->forRecording($rec)) : [],
        ];
    }

    /** @return array<string, mixed> */
    private function describe(QuestEnrollment $run): array
    {
        return [
            'enrollment_id' => $run->getId()?->toRfc4122(),
            'quest' => $run->getQuest()?->getName(),
            'status' => $run->getStatus()->value,
            'started_at' => $run->getCreatedAt()?->format(DATE_ATOM),
            'completion_received_at' => $run->getCompletionReceivedAt()?->format(DATE_ATOM),
            'points' => $run->getPointsAwarded(),
            'node' => $run->getDevice()?->getSlug(),
            'handset' => $run->getHandset()?->displayName(),
            'participant' => $run->getUser() !== null ? ['user_id' => (string) $run->getUser()->getId(), 'guest' => $run->getUser()->isGuest()] : null,
            'quarantine' => $run->isQuarantined() ? ['at' => $run->getQuarantinedAt()?->format(DATE_ATOM), 'reason' => $run->getQuarantineReason()] : null,
            'notes' => array_map(static fn (RunNote $n) => $n->toArray(), $this->notes->forRun($run)),
        ];
    }

    private function run(string $id): QuestEnrollment|string
    {
        $run = Uuid::isValid($id) ? $this->em->find(QuestEnrollment::class, Uuid::fromString($id)) : null;

        return $run instanceof QuestEnrollment ? $run : 'No run (enrollment) with that id.';
    }

    private function author(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }
}
