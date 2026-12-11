import { reactive } from 'vue'

export type Level = 'success' | 'warning' | 'danger' | 'info'
export interface Toast { id: number; level: Level; message: string }

export const toasts = reactive<Toast[]>([])
let next = 1

export function toast(level: Level, message: string, ms = 5000): void {
  const id = next++
  toasts.push({ id, level, message })
  window.setTimeout(() => dismiss(id), ms)
}

export function dismiss(id: number): void {
  const i = toasts.findIndex((t) => t.id === id)
  if (i >= 0) toasts.splice(i, 1)
}
