import React, { useCallback, useEffect, useState } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Alert, Button, Content, Toolbar } from '@pimcore/studio-ui-bundle/components'
import { type Definition, type Run, type Target, RunProgress, StateTag, cell, formatTime, request, useErrorText, loadWhenVisible } from './shared'

const DAY = 24 * 60 * 60
const LIST = 5
const REFRESH = 10000

const tile: React.CSSProperties = { flex: 1, padding: 16, border: '1px solid rgba(0, 0, 0, 0.06)', borderRadius: 8, cursor: 'pointer' }
const box: React.CSSProperties = { flex: 1, minWidth: 320 }

/** What is going on: runs now, errors of the last day, the next scheduled runs. */
export const OverviewPage: React.FC<{ onNavigate: (target: Target) => void }> = ({ onNavigate }) => {
  const { t } = useTranslation()
  const errorText = useErrorText()
  const [definitions, setDefinitions] = useState<Definition[]>()
  const [runs, setRuns] = useState<Run[]>()
  const [error, setError] = useState<string>()

  const load = useCallback(() => {
    Promise.all([request<{ definitions: Definition[] }>('/definitions'), request<{ runs: Run[] }>('/runs?limit=200')])
      .then(([data, list]) => { setDefinitions(data.definitions); setRuns(list.runs); setError(undefined) })
      .catch((e: Error) => { setError(errorText(e)) })
  }, [])
  useEffect(load, [load])
  useEffect(() => {
    if (runs?.some((run) => run.state === 'running' || run.state === 'not_started') !== true) return
    const timer = setTimeout(() => { loadWhenVisible(load) }, REFRESH)
    return () => { clearTimeout(timer) }
  }, [runs])

  const now = Date.now() / 1000
  const active = (runs ?? []).filter((run) => run.state === 'running' || run.state === 'not_started')
  const errors = (runs ?? []).filter((run) => (run.state === 'failed' || run.state === 'finished_with_errors') && run.created > now - DAY)
  const scheduled = (definitions ?? [])
    .filter((definition) => definition.nextRun != null)
    .sort((a, b) => (a.nextRun ?? 0) - (b.nextRun ?? 0))
    .slice(0, LIST)

  const kpis = [
    { key: 'running', count: active.filter((run) => run.state === 'running').length },
    { key: 'queued', count: active.filter((run) => run.state === 'not_started').length },
    { key: 'errors', count: errors.length }
  ]
  const runRow = (run: Run): React.ReactNode => (
    <tr key={ run.id } onClick={ () => { onNavigate({ tab: 'runs', run: run.id }) } } style={ { cursor: 'pointer' } }>
      <td style={ cell }>#{ run.id }</td>
      <td style={ cell }>{ run.name }</td>
      <td style={ cell }><StateTag state={ run.state } /></td>
      <td style={ { ...cell, minWidth: 100 } }>{ run.state === 'running' ? <RunProgress run={ run } size="small" /> : formatTime(run.created) }</td>
    </tr>
  )
  const section = (title: string, rows: React.ReactNode[]): React.ReactNode => (
    <div style={ box }>
      <h3 style={ { margin: '0 0 8px' } }>{ t(`job-runner.overview.${title}`) }</h3>
      { rows.length === 0
        ? <div style={ { opacity: 0.6 } }>{ t('job-runner.overview.nothing') }</div>
        : <table style={ { borderCollapse: 'collapse', width: '100%' } }><tbody>{ rows }</tbody></table> }
    </div>
  )

  return (
    <Content loading={ runs === undefined && error === undefined } style={ { display: 'flex', flexDirection: 'column', height: '100%' } }>
      <Toolbar justify="flex-start" position="top">
        <Button onClick={ load }>{ t('job-runner.reload') }</Button>
      </Toolbar>
      <div style={ { flex: 1, overflow: 'auto', padding: 16 } }>
        { error !== undefined && <Alert message={ error } showIcon type="error" /> }
        <div style={ { display: 'flex', gap: 16, marginBottom: 24 } }>
          { kpis.map((kpi) => (
            <div key={ kpi.key } onClick={ () => { onNavigate({ tab: 'runs' }) } } style={ tile }>
              <div style={ { fontSize: 28, fontWeight: 600 } }>{ kpi.count }</div>
              <div style={ { opacity: 0.7 } }>{ t(`job-runner.overview.${kpi.key}`) }</div>
            </div>
          )) }
        </div>
        <div style={ { display: 'flex', flexWrap: 'wrap', gap: 24 } }>
          { section('active', active.slice(0, LIST).map(runRow)) }
          { section('recent-errors', errors.slice(0, LIST).map(runRow)) }
          { section('next-runs', scheduled.map((definition) => (
            <tr key={ definition.id } onClick={ () => { onNavigate({ tab: 'jobs' }) } } style={ { cursor: 'pointer' } }>
              <td style={ cell }>{ definition.name }</td>
              <td style={ { ...cell, opacity: 0.7 } }>{ definition.group }</td>
              <td style={ { ...cell, whiteSpace: 'nowrap' } }>{ formatTime(definition.nextRun!) }</td>
            </tr>
          ))) }
        </div>
      </div>
    </Content>
  )
}
