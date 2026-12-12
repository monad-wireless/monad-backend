<?php

namespace App\Entity;

use App\Repository\RunNoteRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * One operator note on a run or a recording (2026-12-11). APPEND-ONLY: no setter, no update, no
 * delete. A quarantine, a release and a run-state change write one automatically (App\Admin\
 * RunControl), so the history of why a run left or rejoined the study survives a later release,
 * which clears `quarantine_reason`. Free notes come from the console and the MCP tool lab_run_note.
 *
 * Exactly one subject: a run (`enrollment`) or a recording (`recordingSession`); the database
 * CHECK enforces it. `author` may be removed later (SET NULL); `authorLabel` keeps who it was.
 */
#[ORM\Entity(repositoryClass: RunNoteRepository::class)]
#[ORM\Table(name: 'run_notes')]
#[ORM\Index(name: 'run_note_enrollment_idx', columns: ['enrollment_id', 'created_at'])]
#[ORM\Index(name: 'run_note_recording_idx', columns: ['recording_session_id', 'created_at'])]
class RunNote
{
    public const KIND_NOTE = 'note';
    public const KIND_QUARANTINE = 'quarantine';
    public const KIND_RELEASE = 'release';
    public const KIND_STATE = 'state';
    public const KINDS = [self::KIND_NOTE, self::KIND_QUARANTINE, self::KIND_RELEASE, self::KIND_STATE];

    public const SOURCES = ['console', 'classic', 'mcp'];
    public const MAX_TEXT = 2000;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: QuestEnrollment::class)]
    #[ORM\JoinColumn(name: 'enrollment_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?QuestEnrollment $enrollment;

    #[ORM\ManyToOne(targetEntity: LabSession::class)]
    #[ORM\JoinColumn(name: 'recording_session_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?LabSession $recordingSession;

    #[ORM\Column(length: 16)]
    private string $kind;

    #[ORM\Column(type: 'text')]
    private string $text;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'author_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $author;

    #[ORM\Column(name: 'author_label', length: 180)]
    private string $authorLabel;

    #[ORM\Column(length: 8)]
    private string $source;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    private function __construct(?QuestEnrollment $enrollment, ?LabSession $recording, string $kind, string $text, ?User $author, string $source)
    {
        if (($enrollment === null) === ($recording === null)) {
            throw new \InvalidArgumentException('A note belongs to exactly one run or one recording.');
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown note kind "%s".', $kind));
        }
        if (!in_array($source, self::SOURCES, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown note source "%s".', $source));
        }
        $text = trim($text);
        if ($text === '') {
            throw new \InvalidArgumentException('A note needs text.');
        }
        if (mb_strlen($text) > self::MAX_TEXT) {
            throw new \InvalidArgumentException(sprintf('A note is at most %d characters.', self::MAX_TEXT));
        }
        $this->id = Uuid::v4();
        $this->enrollment = $enrollment;
        $this->recordingSession = $recording;
        $this->kind = $kind;
        $this->text = $text;
        $this->author = $author;
        $this->authorLabel = $author?->getEmail() ?? 'system';
        $this->source = $source;
        $this->createdAt = new \DateTimeImmutable();
    }

    public static function onRun(QuestEnrollment $run, string $kind, string $text, ?User $author, string $source): self
    {
        return new self($run, null, $kind, $text, $author, $source);
    }

    public static function onRecording(LabSession $recording, string $kind, string $text, ?User $author, string $source): self
    {
        return new self(null, $recording, $kind, $text, $author, $source);
    }

    public function getId(): Uuid { return $this->id; }
    public function getEnrollment(): ?QuestEnrollment { return $this->enrollment; }
    public function getRecordingSession(): ?LabSession { return $this->recordingSession; }
    public function getKind(): string { return $this->kind; }
    public function getText(): string { return $this->text; }
    public function getAuthor(): ?User { return $this->author; }
    public function getAuthorLabel(): string { return $this->authorLabel; }
    public function getSource(): string { return $this->source; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** @return array{id: string, subject: string, subject_id: string, kind: string, text: string, author: string, source: string, at: string} */
    public function toArray(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'subject' => $this->enrollment !== null ? 'run' : 'recording',
            'subject_id' => $this->enrollment?->getId()?->toRfc4122() ?? $this->recordingSession?->getId() ?? '',
            'kind' => $this->kind,
            'text' => $this->text,
            'author' => $this->authorLabel,
            'source' => $this->source,
            'at' => $this->createdAt->format(\DateTimeInterface::ATOM),
        ];
    }
}
