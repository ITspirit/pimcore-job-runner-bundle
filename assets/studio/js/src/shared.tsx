import React, { useEffect } from 'react'
import { appConfig, useTranslation } from '@pimcore/studio-ui-bundle/app'
import { IconButton, Progress, Tag } from '@pimcore/studio-ui-bundle/components'
import { useWidgetManager } from '@pimcore/studio-ui-bundle/modules/widget-manager'

/** Below Studio's API prefix (configurable, /pimcore-studio/api by default). */
export const API = `${appConfig.apiPrefix}/job-runner`

/**
 * Calls load now, or - while the browser tab is in the background - once it is shown again (no polling in hidden tabs).
 * Returns what cancels the waiting (e.g. when the component unmounts).
 */
export const loadWhenVisible = (load: () => void): (() => void) => {
  if (!document.hidden) { load(); return () => {} }
  const shown = (): void => { document.removeEventListener('visibilitychange', shown); load() }
  document.addEventListener('visibilitychange', shown)
  return () => { document.removeEventListener('visibilitychange', shown) }
}

/**
 * Calls load (which resolves when its request is done) again $interval ms after the last call ended - never two at once,
 * failed calls included; paused while the browser tab is hidden. interval 0 or less: no reloads.
 */
export const usePolling = (load: () => Promise<unknown>, interval: number, enabled = true): void => {
  useEffect(() => {
    if (!enabled || interval <= 0) return
    let timer: ReturnType<typeof setTimeout> | undefined
    let cancelWaiting = (): void => {}
    let stopped = false
    const next = (): void => {
      timer = setTimeout(() => {
        cancelWaiting = loadWhenVisible(() => { void load().finally(() => { if (!stopped) next() }) })
      }, interval)
    }
    next()
    return () => { stopped = true; clearTimeout(timer); cancelWaiting() }
  }, [load, interval, enabled])
}

/** Header the API wants on requests that change something (the server refuses them without it: CSRF). */
export const REQUEST_HEADERS = { 'X-Requested-With': 'XMLHttpRequest' }

export const cell: React.CSSProperties = { padding: '6px 12px', borderBottom: '1px solid rgba(0, 0, 0, 0.06)', textAlign: 'left', verticalAlign: 'middle' }
export const head: React.CSSProperties = { ...cell, fontWeight: 600, background: 'rgba(114, 46, 209, 0.1)' }

export interface Override { label?: string, value?: unknown, fixed?: boolean }
export interface Preset { name: string, values: Record<string, unknown> }
export interface Definition {
  id: string
  name: string
  command: string
  arguments: string
  description: string
  parameters: Record<string, Override>
  presets: Preset[]
  inputClass: string
  schedule: Schedule
  maxParallel: number
  timeout: number
  loggers: Logger[]
  access: Access
  /** Names of the access lists (configured jobs) that are no user or role on this system. */
  accessUnresolved?: { view: string[], execute: string[] }
  readOnly: boolean
  context: Context
  next: FollowUp[]
  /** Jobs of a group are listed together ('' = none). */
  group: string
  /** Offered in the main navigation ("Job Runner" > group > job). */
  shortcut: boolean
  selection: { enabled: boolean, classes: string[] }
  /** An inactive job is not started at all (by hand, schedule, menus, follow-ups). */
  active: boolean
  /** Ended runs (of these states, none = all) deleted after "days" (0 = never), the newest "keep" stay. */
  cleanup: { states: RunEndState[], days: number, keep: number }
  nextRun?: number | null
  canExecute?: boolean
}
/** Start from the context menu of these element types (objects of these classes): element id into the parameter. */
/** Job started when a run ends: on success, on errors (with errors / failed) or always. */
export interface FollowUp { job: string, when: 'success' | 'error' | 'always', passValues: boolean }
export interface Context { types: Array<'object' | 'asset' | 'document'>, classes: string[], parameter: string }
/** Users/roles (ids) who may see / start a job; empty = everyone with the permission. */
export interface Access { view: number[], execute: number[] }
/** Scheduled starts: cron expression, active, preset name ('' = default values) or input object id. */
export interface Schedule { cron: string, enabled: boolean, preset: string, input: number | null }
/** What reports the end of a run, in order (ADR-0012); fields by type. */
export type LoggerType = 'notification' | 'email' | 'console' | 'application_logger' | 'monolog'
export type RunEndState = 'finished' | 'finished_with_errors' | 'failed' | 'cancelled'
export type LogLevel = 'info' | 'warning' | 'error'
export interface Logger {
  type: LoggerType
  states: RunEndState[]
  level: LogLevel
  stop: boolean
  /** Run states in which "stop" applies; empty = any. */
  stopStates: RunEndState[]
  starter?: boolean
  recipients?: number[]
  to?: string[]
  subject?: string
  headline?: string
  text?: string
  channel?: string
}
/** An argument or option of a command (start form field). */
export interface Parameter {
  name: string
  kind: 'argument' | 'option'
  type: 'flag' | 'value' | 'array'
  required: boolean
  default: unknown
  description: string
  label?: string
  input?: ParameterField
}
/** Field of the start form from the command's #[JobParameter] (text if none). */
export interface ParameterField {
  type: 'text' | 'select' | 'number' | 'date' | 'element' | 'folder' | 'class' | 'language' | 'file'
  options?: Array<{ value: string, label: string }>
  elementType?: 'object' | 'asset' | 'document'
  classes?: string[]
  pattern?: string
  /** file: allowed file name extensions (none = any) */
  fileTypes?: string[]
  min?: number
  max?: number
}
export interface Permissions { execute: boolean, define: boolean, admin: boolean }
export interface Run {
  id: number
  name: string
  definition: string | null
  /** Command line - with the definition's fixed arguments only for who defines jobs, else the command's name. */
  command: string
  commandName: string
  state: string
  error: string | null
  exitCode: number | null
  ownerId: number | null
  owner: string | null
  created: number
  modified: number
  values: Record<string, unknown>
  input: { id: number, path: string, class: string } | null
  scheduled: boolean
  element: { type: string, id: number, path: string } | null
  /** Number of objects selected in a listing the run was started for. */
  selection: number | null
  previous: number | null
  progress: { total: number, done: number } | null
  message: string | null
  warnings: string[]
  reportFailed: string[] | null
  warningCount: number
  artifacts: Artifact[]
  log?: string
  logOffset?: number
}

/** Result of a run: a file to download or an element to open. */
export type Artifact = { type: 'file', name: string, label: string, size: number } | { type: 'object' | 'asset' | 'document', id: number, label: string }

/** Progress bar of a run (nothing without a total). */
export const RunProgress: React.FC<{ run: Run, size?: 'small' | 'default' }> = ({ run, size = 'default' }) => {
  if (run.progress === null || run.progress.total <= 0) return null
  const percent = Math.min(100, Math.floor(run.progress.done / run.progress.total * 100))
  const status = run.state === 'running' ? 'active' : (run.state === 'failed' ? 'exception' : (run.state === 'finished' ? 'success' : 'normal'))
  return (
    <Progress
      format={ () => size === 'small' ? `${percent} %` : `${run.progress!.done} / ${run.progress!.total}` }
      percent={ percent }
      size={ size }
      status={ status }
    />
  )
}

/** Icon action of a list row, with the title as tooltip. */
export const Action = React.forwardRef<unknown, { icon: string, title: string, onClick?: () => void, href?: string, danger?: boolean, disabled?: boolean }>(
  ({ icon, title, ...props }, ref) => (
    <IconButton { ...props } aria-label={ title } icon={ { value: icon } } ref={ ref } tooltip={ { title } } type="text" />
  )
)
Action.displayName = 'Action'

/** Error of the API: translation key + its parameters. */
export class ApiError extends Error {
  constructor (message: string, public params: Record<string, string> = {}) {
    super(message)
  }
}

/** Translated text of an error (API errors are translation keys). */
export const useErrorText = (): ((error: Error) => string) => {
  const { t } = useTranslation()
  return (error: Error) => t(error.message, error instanceof ApiError ? error.params : {})
}

/** fetch with the Studio session; throws the backend's message (translation key or text). */
export const request = async <T, >(path: string, method = 'GET', body?: unknown, signal?: AbortSignal): Promise<T> => {
  const response = await fetch(API + path, {
    method,
    credentials: 'same-origin',
    headers: body === undefined ? REQUEST_HEADERS : { ...REQUEST_HEADERS, 'Content-Type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify(body),
    signal
  })
  if (!response.ok) {
    const data = await response.json().catch(() => ({})) as { message?: string, detail?: string, params?: Record<string, string> }
    throw new ApiError(data.message ?? data.detail ?? `HTTP ${response.status}`, data.params)
  }
  return await response.json() as T
}

/** The Job Runner tab and where to go in it. */
export type Tab = 'overview' | 'jobs' | 'runs'
export interface Target { tab: Tab, run?: number }
const NAVIGATE = 'job-runner:navigate'
let pendingTarget: Target | undefined
export const JOB_RUNNER_WIDGET = {
  name: 'job-runner',
  id: 'job-runner',
  component: 'job-runner',
  config: { translationKey: 'job-runner.menu', icon: { type: 'name' as const, value: 'automation' } }
}

/** Opens (or brings to front) the Job Runner tab, optionally at a sub tab / run. */
export const useOpenJobRunner = (): ((target?: Target) => void) => {
  const widgets = useWidgetManager()
  return (target?: Target) => {
    if (target !== undefined) {
      pendingTarget = target
      window.dispatchEvent(new Event(NAVIGATE))
    }
    widgets.openMainWidget(JOB_RUNNER_WIDGET)
  }
}

/** Calls onTarget with targets requested by useOpenJobRunner (also one requested before the tab existed). */
export const useNavigationTarget = (onTarget: (target: Target) => void): void => {
  useEffect(() => {
    const take = (): void => {
      if (pendingTarget === undefined) return
      const target = pendingTarget
      pendingTarget = undefined
      onTarget(target)
    }
    take()
    window.addEventListener(NAVIGATE, take)
    return () => { window.removeEventListener(NAVIGATE, take) }
  }, [])
}

/** Opens the start dialog of a job (handled by the sidebar entry), optionally for selected objects. */
export const START_JOB = 'job-runner:start'
export interface StartJob { id: string, selection?: number[] }
export const startJob = (detail: StartJob): void => { window.dispatchEvent(new CustomEvent<StartJob>(START_JOB, { detail })) }

/** Definitions changed (loaded by the jobs page) - the navigation shortcuts follow. */
export const DEFINITIONS_CHANGED = 'job-runner:definitions'

export const formatTime = (timestamp: number): string => new Date(timestamp * 1000).toLocaleString()

/** Duration between start and last change, e.g. "1 min 5 s". */
export const formatDuration = (run: Run): string => {
  const seconds = Math.max(0, (run.state === 'running' ? Math.floor(Date.now() / 1000) : run.modified) - run.created)
  return seconds < 60 ? `${seconds} s` : `${Math.floor(seconds / 60)} min ${seconds % 60} s`
}

const COLORS: Record<string, string> = {
  running: 'processing',
  finished: 'success',
  finished_with_errors: 'warning',
  failed: 'error',
  cancelled: 'default',
  not_started: 'default'
}

export const StateTag: React.FC<{ state: string }> = ({ state }) => {
  const { t } = useTranslation()
  return <Tag color={ COLORS[state] ?? 'default' }>{ t(`job-runner.state.${state}`) }</Tag>
}

/** Label of a parameter: the definition's label, else its name ("--name" for options). */
export const parameterLabel = (parameter: Parameter): string =>
  parameter.label !== undefined && parameter.label !== '' ? parameter.label : (parameter.kind === 'option' ? `--${parameter.name}` : parameter.name)

/** Input for a parameter value: checkbox (flag), tags (array) or text. */
