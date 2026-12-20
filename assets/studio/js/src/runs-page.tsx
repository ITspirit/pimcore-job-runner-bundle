import React, { useCallback, useEffect, useRef, useState } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Alert, Button, Card, Checkbox, Content, InputNumber, Modal, Pagination, Popconfirm, Select, Toolbar, useMessage } from '@pimcore/studio-ui-bundle/components'
import { useElementHelper } from '@pimcore/studio-ui-bundle/modules/element'
import { API, Action, type Artifact, type Definition, type Permissions, type Run, type RunEndState, RunProgress, StateTag, cell, formatDuration, formatTime, head, request, useErrorText, usePolling } from './shared'

/** Refresh interval while a run is running (ms). */
const REFRESH = 2000

/** The end of the log kept in the browser while following a run (characters) - the download has all. */
const MAX_LOG = 512 * 1024

/** The last MAX_LOG characters of the text, from a line start. */
const logTail = (text: string): string => {
  if (text.length <= MAX_LOG) return text
  const tail = text.slice(-MAX_LOG)
  return tail.slice(tail.indexOf('\n') + 1)
}

/** The log, error lines ("!" after the time) red - rendered again only when the text changes. */
const Log = React.memo<{ text: string }>(({ text }) => (
  <>
    { text.split('\n').map((line, index) => /^\S+ \S+ ! /.test(line)
      ? <div key={ index } style={ { color: '#ff7875' } }>{ line }</div>
      : <div key={ index }>{ line === '' ? '\u00a0' : line }</div>) }
  </>
))
Log.displayName = 'Log'

const END_STATES: RunEndState[] = ['finished', 'finished_with_errors', 'failed', 'cancelled']

/**
 * Deletes ended runs with log and result files - job runner admins, whatever
 * the jobs' cleanup settings say: by state, job and age.
 */
const DeleteRunsModal: React.FC<{ jobs: Definition[], onClose: (deleted: boolean) => void }> = ({ jobs, onClose }) => {
  const { t } = useTranslation()
  const errorText = useErrorText()
  const message = useMessage()
  const [states, setStates] = useState<RunEndState[]>([])
  const [definition, setDefinition] = useState('')
  const [days, setDays] = useState(0)
  const [busy, setBusy] = useState(false)
  const submit = (): void => {
    setBusy(true)
    request<{ deleted: number, more: boolean }>('/runs/delete', 'POST', { states, definition, days })
      .then(({ deleted, more }) => {
        void message.success(t('job-runner.runs-deleted', { count: deleted }))
        if (more) void message.info(t('job-runner.runs-deleted-more'))
        onClose(true)
      })
      .catch((e: Error) => { void message.error(errorText(e)); setBusy(false) })
  }

  return (
    <Modal
      okButtonProps={ { danger: true, disabled: states.length === 0, loading: busy } }
      okText={ t('job-runner.delete-runs') }
      onCancel={ () => { onClose(false) } }
      onOk={ submit }
      open
      title={ t('job-runner.delete-runs') }
    >
      <p style={ { opacity: 0.7 } }>{ t('job-runner.delete-runs-hint') }</p>
      <div style={ { margin: '12px 0 4px' } }><strong>{ t('job-runner.delete-runs-states') }</strong></div>
      <Checkbox.Group
        onChange={ (value) => { setStates(value as RunEndState[]) } }
        options={ END_STATES.map((state) => ({ value: state, label: t(`job-runner.state.${state}`) })) }
        value={ states }
      />
      <div style={ { margin: '12px 0 4px' } }><strong>{ t('job-runner.delete-runs-job') }</strong></div>
      <Select
        onChange={ setDefinition }
        optionFilterProp="label"
        options={ [{ value: '', label: t('job-runner.all-jobs') }, ...jobs.map((job) => ({ value: job.id, label: job.name }))] }
        showSearch
        style={ { width: '100%' } }
        value={ definition }
      />
      <div style={ { margin: '12px 0 4px' } }><strong>{ t('job-runner.delete-runs-days') }</strong></div>
      <InputNumber min={ 0 } onChange={ (v) => { setDays(Number(v ?? 0)) } } value={ days } />
      <div style={ { fontSize: 12, opacity: 0.7 } }>{ t('job-runner.delete-runs-days-hint') }</div>
    </Modal>
  )
}

/** Link of a result: download of a file, the element opened in Studio. */
const ArtifactLink: React.FC<{ runId: number, artifact: Artifact }> = ({ runId, artifact }) => {
  const { openElement } = useElementHelper()
  if (artifact.type === 'file') {
    return <a download href={ `${API}/runs/${runId}/files/${encodeURIComponent(artifact.name)}` }>{ artifact.label } ({ Math.ceil(artifact.size / 1024) } KB)</a>
  }
  const type = artifact.type === 'object' ? 'data-object' : artifact.type
  return <a onClick={ () => { void openElement({ id: artifact.id, type }) } }>{ artifact.label }</a>
}

/**
 * Details and log of a run, refreshed while it runs: the log is fetched
 * incrementally and follows the end unless scrolled up.
 */
const RunDetail: React.FC<{ id: number, canCancel: (run: Run) => boolean, canStart: boolean, onChanged: (run?: number) => void }> = ({ id, canCancel, canStart, onChanged }) => {
  const { t } = useTranslation()
  const message = useMessage()
  const errorText = useErrorText()
  const { openElement } = useElementHelper()
  const [run, setRun] = useState<Run>()
  const [logText, setLogText] = useState('')
  const offset = useRef(0)
  const log = useRef<HTMLPreElement>(null)
  const follow = useRef(true)

  const load = useCallback(async () => {
    await request<Run>(`/runs/${id}?since=${offset.current}`)
      .then((data) => {
        offset.current = data.logOffset ?? offset.current
        if (data.log !== undefined && data.log !== '') setLogText((text) => logTail(text + data.log))
        setRun(data)
      })
      .catch((e: Error) => { void message.error(errorText(e)) })
  }, [id])
  useEffect(() => { void load() }, [load])
  usePolling(load, REFRESH, run?.state === 'running')
  useEffect(() => { if (follow.current) log.current?.scrollTo(0, log.current.scrollHeight) }, [logText])

  const cancel = (): void => {
    request(`/runs/${id}/cancel`, 'POST').then(() => { void load(); onChanged() }).catch((e: Error) => { void message.error(errorText(e)) })
  }

  const rerun = (): void => {
    request<{ run: number }>(`/runs/${id}/rerun`, 'POST')
      .then(({ run: newRun }) => { void message.success(t('job-runner.started', { name: run?.name ?? '', run: newRun })); onChanged(newRun) })
      .catch((e: Error) => { void message.error(errorText(e)) })
  }

  if (run === undefined) return null
  const values = Object.entries(run.values ?? {})

  return (
    <div style={ { display: 'flex', flexDirection: 'column', height: '100%', minHeight: 0 } }>
      <div style={ { display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap', marginBottom: 8 } }>
        <StateTag state={ run.state } />
        <span>{ formatTime(run.created) } · { formatDuration(run) }{ run.scheduled ? ` · ${t('job-runner.scheduled')}` : (run.owner !== null ? ` · ${run.owner}` : '') }</span>
        <span style={ { flex: 1 } } />
        { run.state === 'running' && canCancel(run) && (
          <Popconfirm onConfirm={ cancel } title={ t('job-runner.cancel-confirm') }>
            <Button danger>{ t('job-runner.cancel') }</Button>
          </Popconfirm>
        ) }
        { canStart && run.state !== 'running' && <Button onClick={ rerun }>{ t('job-runner.rerun') }</Button> }
        <Button href={ `${API}/runs/${run.id}/log` } target="_blank">{ t('job-runner.download-log') }</Button>
      </div>
      <code style={ { marginBottom: 8 } }>bin/console { run.command }</code>
      { run.element !== null && (
        <div style={ { marginBottom: 8 } }>
          { t('job-runner.started-for') }:{ ' ' }
          <a onClick={ () => { void openElement({ id: run.element!.id, type: run.element!.type === 'object' ? 'data-object' : run.element!.type as 'asset' | 'document' }) } }>{ run.element.path }</a>
        </div>
      ) }
      { run.selection !== null && <div style={ { marginBottom: 8 } }>{ t('job-runner.started-for') }: { t('job-runner.selection-count', { count: run.selection }) }</div> }
      { run.previous !== null && (
        <div style={ { marginBottom: 8 } }>
          { t('job-runner.follow-up-of') }:{ ' ' }
          <a onClick={ () => { onChanged(run.previous!) } }>#{ run.previous }</a>
        </div>
      ) }
      { run.input !== null && (
        <div style={ { marginBottom: 8 } }>
          { t('job-runner.input', { class: run.input.class }) }:{ ' ' }
          <a onClick={ () => { void openElement({ id: run.input!.id, type: 'data-object' }) } }>{ run.input.path }</a>
        </div>
      ) }
      { values.length > 0 && (
        <div style={ { marginBottom: 8, fontSize: 12 } }>
          { values.map(([name, value]) => <div key={ name }><strong>{ name }</strong>: { Array.isArray(value) ? value.join(', ') : String(value) }</div>) }
        </div>
      ) }
      { (run.message !== null || (run.progress?.total ?? 0) > 0) && (
        <div style={ { marginBottom: 8 } }>
          { run.message !== null && <div>{ run.message }</div> }
          <RunProgress run={ run } />
        </div>
      ) }
      { run.error !== null && <Alert message={ run.error } showIcon style={ { marginBottom: 8 } } type="error" /> }
      { run.reportFailed !== null && run.reportFailed.length > 0 && (
        <Alert message={ t('job-runner.report-failed', { parts: run.reportFailed.join(', ') }) } showIcon style={ { marginBottom: 8 } } type="warning" />
      ) }
      { run.warningCount > 0 && (
        <Alert
          description={ (
            <ul style={ { margin: 0, paddingLeft: 18, maxHeight: 120, overflow: 'auto' } }>
              { run.warnings.map((warning, index) => <li key={ index }>{ warning }</li>) }
              { run.warningCount > run.warnings.length && <li>{ t('job-runner.more-warnings', { count: run.warningCount - run.warnings.length }) }</li> }
            </ul>
          ) }
          message={ t('job-runner.warnings', { count: run.warningCount }) }
          showIcon
          style={ { marginBottom: 8 } }
          type="warning"
        />
      ) }
      { run.artifacts.length > 0 && (
        <div style={ { marginBottom: 8 } }>
          <strong>{ t('job-runner.results') }:</strong>
          <ul style={ { margin: '4px 0 0', paddingLeft: 18 } }>
            { run.artifacts.map((artifact, index) => <li key={ index }><ArtifactLink artifact={ artifact } runId={ run.id } /></li>) }
          </ul>
        </div>
      ) }
      <pre
        onScroll={ (e) => { const el = e.currentTarget; follow.current = el.scrollHeight - el.scrollTop - el.clientHeight < 40 } }
        ref={ log }
        style={ { flex: 1, margin: 0, padding: 12, overflow: 'auto', background: '#1e1e1e', color: '#d4d4d4', fontSize: 12, borderRadius: 6, minHeight: 200 } }
      >
        { logText === '' ? t('job-runner.no-log') : <Log text={ logText.replace(/\n$/, '') } /> }
      </pre>
    </div>
  )
}

/** Automatic reload of the run list (ms, 0 = manual), the choice kept in the browser. */
const INTERVALS = [0, 5000, 10000, 30000, 60000]
const INTERVAL_KEY = 'job-runner.runs-refresh'
const PAGE_SIZE = 25

/** Keeps the place of an action that a row does not have - the other icons stay in their column. */
const Slot: React.FC<{ children?: React.ReactNode }> = ({ children }) =>
  <span style={ { display: 'inline-block', minWidth: 32, textAlign: 'center' } }>{ children }</span>

/** Width of the details panel. */
const PANEL = 'min(960px, 75%)'

/** A run's file to download directly: its only result file. */
const onlyFile = (run: Run): Extract<Artifact, { type: 'file' }> | undefined => {
  const files = run.artifacts.filter((artifact): artifact is Extract<Artifact, { type: 'file' }> => artifact.type === 'file')
  return files.length === 1 ? files[0] : undefined
}

/**
 * All runs, newest first, over the full width with actions per row; a click
 * opens the run's details and log in a panel from the right ($run: open this one).
 */
export const RunsPage: React.FC<{ run?: number }> = ({ run: requested }) => {
  const { t } = useTranslation()
  const message = useMessage()
  const errorText = useErrorText()
  const [runs, setRuns] = useState<Run[]>()
  const [total, setTotal] = useState(0)
  const [page, setPage] = useState(1)
  const [pageSize, setPageSize] = useState(PAGE_SIZE)
  const [refresh, setRefresh] = useState<number>(() => {
    const saved = Number(localStorage.getItem(INTERVAL_KEY) ?? 5000)
    return INTERVALS.includes(saved) ? saved : 5000
  })
  const [selected, setSelected] = useState<number>()
  const [permissions, setPermissions] = useState<Permissions>({ execute: false, define: false, admin: false })
  const [userId, setUserId] = useState<number>()
  const [error, setError] = useState<string>()
  const [jobs, setJobs] = useState<Definition[]>([])
  const [deleting, setDeleting] = useState(false)

  // the latest request wins: one still running is aborted (no older answer overwrites a newer one)
  const pending = useRef<AbortController>()
  const fetchRuns = useCallback(async (withTotal: boolean) => {
    pending.current?.abort()
    const controller = new AbortController()
    pending.current = controller
    await request<{ runs: Run[], total: number | null }>(`/runs?limit=${pageSize}&offset=${(page - 1) * pageSize}${withTotal ? '' : '&count=0'}`, 'GET', undefined, controller.signal)
      .then((data) => { setRuns(data.runs); if (data.total !== null) setTotal(data.total); setError(undefined) })
      .catch((e: Error) => { if (!controller.signal.aborted) setError(errorText(e)) })
  }, [page, pageSize])
  const load = useCallback(() => { void fetchRuns(true) }, [fetchRuns])
  // automatic reloads without counting all runs again
  const reload = useCallback(async () => { await fetchRuns(false) }, [fetchRuns])
  useEffect(() => {
    request<{ permissions: Permissions, userId: number, definitions: Definition[] }>('/definitions')
      .then((data) => { setPermissions(data.permissions); setUserId(data.userId); setJobs(data.definitions) })
      .catch(() => {})
  }, [])
  useEffect(load, [load])
  useEffect(() => () => { pending.current?.abort() }, [])
  useEffect(() => {
    // the end of a run (Mercure) reloads at once
    window.addEventListener('job-runner:run-ended', load)
    return () => { window.removeEventListener('job-runner:run-ended', load) }
  }, [load])
  // the next reload after the last one ended; paused while the browser tab is hidden
  usePolling(reload, refresh)
  const changeInterval = (value: number): void => { setRefresh(value); localStorage.setItem(INTERVAL_KEY, String(value)) }
  useEffect(() => { if (requested !== undefined) { setSelected(requested); load() } }, [requested])
  useEffect(() => {
    if (selected === undefined) return
    const close = (e: KeyboardEvent): void => { if (e.key === 'Escape') setSelected(undefined) }
    window.addEventListener('keydown', close)
    return () => { window.removeEventListener('keydown', close) }
  }, [selected])

  const canCancel = (run: Run): boolean => permissions.admin || (permissions.execute && run.ownerId === userId)
  const changed = (run?: number): void => { load(); if (run !== undefined) setSelected(run) }
  const rerun = (run: Run): void => {
    request<{ run: number }>(`/runs/${run.id}/rerun`, 'POST')
      .then(({ run: newRun }) => { void message.success(t('job-runner.started', { name: run.name, run: newRun })); changed(newRun) })
      .catch((e: Error) => { void message.error(errorText(e)) })
  }
  const cancel = (run: Run): void => {
    request(`/runs/${run.id}/cancel`, 'POST').then(() => { changed() }).catch((e: Error) => { void message.error(errorText(e)) })
  }
  const current = runs?.find((run) => run.id === selected)

  return (
    <Content loading={ runs === undefined && error === undefined } style={ { display: 'flex', flexDirection: 'column', height: '100%' } }>
      <Toolbar justify="space-between" position="top">
        <div style={ { display: 'flex', gap: 8, alignItems: 'center' } }>
          <Action icon="refresh" onClick={ load } title={ t('job-runner.reload') } />
          <Select
            onChange={ changeInterval }
            options={ INTERVALS.map((value) => ({ value, label: value === 0 ? t('job-runner.refresh.manual') : t('job-runner.refresh.every', { seconds: value / 1000 }) })) }
            style={ { width: 190 } }
            value={ refresh }
          />
          { permissions.admin && <Action icon="trash" onClick={ () => { setDeleting(true) } } title={ t('job-runner.delete-runs') } /> }
        </div>
        { total > 0 && (
          <Pagination
            current={ page }
            defaultPageSize={ PAGE_SIZE }
            maxPageSize={ 1000 }
            onChange={ (current, size) => { setPage(size === pageSize ? current : 1); setPageSize(size) } }
            showSizeChanger
            showTotal={ (count) => t('pagination.show-total', { total: count }) }
            total={ total }
          />
        ) }
      </Toolbar>
      { error !== undefined && <Alert message={ error } showIcon type="error" /> }
      { deleting && <DeleteRunsModal jobs={ jobs } onClose={ (deleted) => { setDeleting(false); if (deleted) { setSelected(undefined); load() } } } /> }
      <div style={ { position: 'relative', flex: 1, minHeight: 0, overflow: 'hidden' } }>
        <div style={ { height: '100%', overflow: 'auto', padding: 16 } }>
          { runs?.length === 0 && <Alert message={ t('job-runner.no-runs') } showIcon type="info" /> }
          { runs !== undefined && runs.length > 0 && (
            <table style={ { borderCollapse: 'collapse', width: '100%' } }>
              <thead>
                <tr>
                  <th style={ head }>#</th>
                  <th style={ head }>{ t('job-runner.field.name') }</th>
                  <th style={ head }>{ t('job-runner.field.state') }</th>
                  <th style={ head }>{ t('job-runner.field.started') }</th>
                  <th style={ head }>{ t('job-runner.field.duration') }</th>
                  <th style={ head }>{ t('job-runner.field.progress') }</th>
                  <th style={ head }>{ t('job-runner.field.user') }</th>
                  <th style={ head } />
                </tr>
              </thead>
              <tbody>
                { runs.map((run) => {
                  const file = onlyFile(run)
                  return (
                    <tr
                      key={ run.id }
                      onClick={ () => { setSelected(run.id) } }
                      style={ { cursor: 'pointer', background: run.id === selected ? 'rgba(114, 46, 209, 0.08)' : undefined } }
                    >
                      <td style={ cell }>{ run.id }</td>
                      <td style={ cell }>{ run.name }</td>
                      <td style={ cell }><StateTag state={ run.state } /></td>
                      <td style={ { ...cell, whiteSpace: 'nowrap' } }>{ formatTime(run.created) }</td>
                      <td style={ { ...cell, whiteSpace: 'nowrap' } }>{ formatDuration(run) }</td>
                      <td style={ { ...cell, minWidth: 120 } }><RunProgress run={ run } size="small" /></td>
                      <td style={ cell }>{ run.scheduled ? t('job-runner.scheduled') : (run.owner ?? '') }</td>
                      <td onClick={ (e) => { e.stopPropagation() } } style={ { ...cell, whiteSpace: 'nowrap', textAlign: 'right' } }>
                        <Slot>
                          { file !== undefined && (
                            <Action href={ `${API}/runs/${run.id}/files/${encodeURIComponent(file.name)}` } icon="download" title={ t('job-runner.download-result', { name: file.label }) } />
                          ) }
                          { file === undefined && run.artifacts.length > 0 && (
                            <Action icon="download" onClick={ () => { setSelected(run.id) } } title={ t('job-runner.results') } />
                          ) }
                        </Slot>
                        <Slot>
                          { run.state === 'running' && canCancel(run) && (
                            <Popconfirm onConfirm={ () => { cancel(run) } } title={ t('job-runner.cancel-confirm') }>
                              <Action danger icon="cancel" title={ t('job-runner.cancel') } />
                            </Popconfirm>
                          ) }
                          { permissions.execute && run.state !== 'running' && run.state !== 'not_started' && (
                            <Action icon="refresh" onClick={ () => { rerun(run) } } title={ t('job-runner.rerun') } />
                          ) }
                        </Slot>
                        <Slot><Action href={ `${API}/runs/${run.id}/log` } icon="file" title={ t('job-runner.download-log') } /></Slot>
                        <Slot><Action icon="show-details" onClick={ () => { setSelected(run.id) } } title={ t('job-runner.details') } /></Slot>
                      </td>
                    </tr>
                  )
                }) }
              </tbody>
            </table>
          ) }
        </div>
        <div
          style={ {
            position: 'absolute',
            top: 0,
            right: 0,
            bottom: 0,
            width: PANEL,
            display: 'flex',
            flexDirection: 'column',
            boxShadow: '-6px 0 16px rgba(0, 0, 0, 0.12)',
            transform: selected === undefined ? 'translateX(105%)' : 'translateX(0)',
            transition: 'transform 0.25s ease'
          } }
        >
          { selected !== undefined && (
            <Card
              extra={ <Action icon="close" onClick={ () => { setSelected(undefined) } } title={ t('job-runner.close') } /> }
              style={ { height: '100%', display: 'flex', flexDirection: 'column', borderRadius: 0 } }
              styles={ { body: { flex: 1, minHeight: 0, overflow: 'hidden' } } }
              title={ `#${selected} ${current?.name ?? ''}` }
            >
              <RunDetail canCancel={ canCancel } canStart={ permissions.execute } id={ selected } key={ selected } onChanged={ changed } />
            </Card>
          ) }
        </div>
      </div>
    </Content>
  )
}
