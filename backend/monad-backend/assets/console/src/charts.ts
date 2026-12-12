// Series definitions shared by every chart of runs, so a colour means one state everywhere.
import type { Series } from './components/TimelineChart.vue'

export const RUN_SERIES: Series[] = [
  { key: 'completed', label: 'Completed', tone: 'ok' },
  { key: 'in_progress', label: 'In progress', tone: 'live' },
  { key: 'abandoned', label: 'Abandoned', tone: 'muted' },
  { key: 'failed', label: 'Failed', tone: 'bad' },
]

export const RECORDING_SERIES: Series[] = [{ key: 'recordings', label: 'Recordings uploaded', tone: 'ok' }]
