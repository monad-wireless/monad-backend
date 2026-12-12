// Shapes of /admin/api responses (ConsoleApiController). Kept by hand next to the controller.

export interface UserRef { id: string; name: string | null; email: string | null; guest: boolean; operator: boolean; stage: string }
export interface SignupRef {
  id: string; email: string; name: string | null; platform: string; availability: string; status: string
  notes: string | null; created_at: string | null; invited_at: string | null
}
export interface Run {
  id: string; started_at: string | null; completed_at: string | null; status: string; quest: string | null
  node: string | null; handset: string | null; points: number | null; quarantined: boolean; user: UserRef | null
}
export interface Attention { key: string; state: 'warn' | 'bad'; count: number; text: string; href: string }
export interface Activity { started: number; completed: number; abandoned: number; failed: number; in_progress: number; sessions: number; bytes: number; incomplete: number }

export interface TodayResponse {
  read_at: string
  attention: Attention[]
  live_quests: { id: string; name: string; audience: string; closes: string | null; runs_today: number; runs_total: number; to: string }[]
  recent: Run[]
  week: Activity
  counts: Record<string, number>
}
export interface FleetResponse { reachable: boolean; read_at: string | null; expected: number | null; reporting: number | null; nodes: string[] }

export interface PeopleRow {
  key: string; stage: string; user: UserRef | null; signup: SignupRef | null
  runs: { started?: number; completed?: number; points?: number; last_at?: string | null } | null
  since: string | null; last_at: string | null
}
export interface PeopleResponse { stages: Record<string, string>; counts: Record<string, number>; rows: PeopleRow[] }

export interface PersonResponse {
  user: UserRef & { status: string; cohort: string | null; created_at: string | null; pass: string | null; self: boolean }
  signup: SignupRef | null
  stats: Record<string, unknown>
  quests: { name: string; quest_id: string | null; runs: number; completed: number; open: number; ended: number; points: number; last: string | null }[]
  runs: Run[]
  activity: { at: string; what: string; detail: string; to: string | null }[]
  sessions: { id: string; short: string; first_at: string | null; complete: boolean }[]
  handsets: { id: string; name: string; platform: string; last_seen: string | null }[]
  access_statuses: string[]
}

export interface Credentials { level: string; message: string; person: UserRef; password: string; subject: string; body: string; eml: string }
export interface Result { level: 'success' | 'warning' | 'danger'; message: string }

export interface RangeInfo { key: string; label: string; from: string | null; to: string | null; relative: boolean }
export interface StatsResponse {
  range: RangeInfo
  timeline: { bucket: 'hour' | 'day'; series: Record<string, number | string>[]; totals: Record<string, number> }
  by_quest: { quest_id: string; quest: string; started: number; completed: number; in_progress: number; failed: number; abandoned: number; participants: number; median_seconds: number | null }[]
  phones_by_model: { platform: string; model: string; phones: number; runs: number }[]
}

export interface RunsResponse { read_at: string; rows: Run[]; windows: Record<'24h' | '7d' | 'all', Activity>; statuses: string[]; limit: number }

// ── Run, recording, handset (phase 2) ───────────────────────────────────────────────────
export type Quarantine = { at: string | null; reason: string | null } | null
export interface Note { id: string; subject: 'run' | 'recording'; subject_id: string; kind: 'note' | 'quarantine' | 'release' | 'state'; text: string; author: string; source: string; at: string }
export interface Block { name: string; rows: Record<string, string> }
export interface Figures { urls: Record<string, string>; info_url: string | null; reason: string | null; floor: string | null }
export interface Scan { received_at: string; recording: string | null; lab_session: string; zone: string; direction: string; token: string; mono_ns: string }
export interface SessionRow {
  id: string; short: string; first_at: string | null; complete: boolean; artefacts_count: number; bytes: number
  quest: string | null; platform: string | null; machine: string | null; participant: string; user_id: string | null
  enrollment_id: string | null; quarantine: Quarantine; out_of_study: boolean
}
export interface RunDetail {
  id: string; status: string
  quest: { id: string; name: string; revision: number | null } | null
  user: { id: string; name: string | null; email: string | null; guest: boolean } | null
  node: string | null; handset: { id: string; name: string } | null
  started_at: string | null; completed_client_at: string | null; completion_received_at: string | null
  points: number | null; awarded_at: string | null; data_path: string | null; realised_route: string[] | null
  quarantine: Quarantine; notes: Note[]; statuses: string[]; can_complete: boolean
  timeline: { index: number | null; name: string; type: string | null; status: string | null; started_at: string | null; completed_at: string | null; seconds: number | null; mono_ns: string | null; data: unknown; skips: { code: string | null; message: string | null }[] }[]
  handset_snapshot: Block[]
  sessions: (SessionRow & { figures: Figures })[]
  scans: Scan[]
}
export interface RecordingDetail extends SessionRow {
  participant_id: string
  user: { id: string; name: string | null; email: string | null } | null
  enrollment: { id: string; status: string; quarantine: Quarantine } | null
  handset: { id: string; name: string } | null
  build: string | null; site: string | null; roles: string[]
  started_at: string | null; ended_at: string | null; duration_seconds: number | null; interrupted: string | null; completed_at: string | null
  artefacts: { file: string; bytes: number; content_type: string | null; transport: string | null; stored_at: string | null; download: string | null }[]
  seals: { sha: string; state: string; sweeps: number; received_at: string | null; verified_at: string | null; reasons: string[] }[]
  references: { sweep: string; status: string; phase: string | null; count: number | null; coverage: string | null; protocol: string; reasons: string[] }[]
  figures: Figures; notes: Note[]; sidecar: Block[]; scans: Scan[]
}
export interface HandsetDetail {
  id: string; name: string; label: string | null; installation_id: string; platform: string; machine: string | null
  manufacturer: string | null; model: string | null; os: string | null; build: string | null; runs_count: number
  first_seen: string; last_seen: string; descriptor: Block[]
  runs: { id: string; started_at: string | null; completed_at: string | null; status: string; quest: string | null; node: string | null; quarantined: boolean; user: { id: string; name: string | null; email: string | null } | null }[]
  sessions: SessionRow[]
  by_machine: { platform: string; machine: string | null; installations: number; enrollments: number }[]
}

export interface Pass {
  id: string; label: string; code: string; cohort: string; state: string; valid_from: string; valid_to: string
  max_accounts: number | null; quests: string[]; guests: number; runs: number; completed: number
}
export interface EventResponse {
  passes: Pass[]
  selected: Pass | null
  detail: null | {
    by_quest: { quest_id: string; quest: string; started: number; completed: number; in_progress: number; failed: number; abandoned: number; median_seconds: number | null }[]
    timeline: { hour: string; started: number; completed: number }[]
    recent: { id: string; user_id: string; guest: string; quest: string; status: string; started_at: string; completed_at: string | null; handset: string | null; quarantined: boolean }[]
    live: { run_id: string; engine: string; enrollment_id: string; guest: string; quest: string; opened_at: string; synced_at: string; idle_seconds: number; events: number; stale: boolean }[]
    problems: { state: 'warn' | 'bad'; text: string }[]
  }
  live_window_seconds: number
  read_at: string
}
