import React, { useCallback, useEffect, useRef, useState } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Alert, Button, Content, Icon, Popconfirm, Segmented, Tag, Toolbar, useMessage } from '@pimcore/studio-ui-bundle/components'
import { DefinitionModal, EMPTY_DEFINITION } from './definition-modal'
import { API, Action, DEFINITIONS_CHANGED, type Definition, type FollowUp, type Permissions, cell, formatTime, head, request, useErrorText } from './shared'
import { StartModal } from './start-modal'

/** Jobs by group (no group last), then by name. */
export const byGroup = (a: Definition, b: Definition): number =>
  a.group === b.group ? a.name.localeCompare(b.name) : (a.group === '' ? 1 : (b.group === '' ? -1 : a.group.localeCompare(b.group)))

type View = 'grouped' | 'name' | 'time' | 'dependencies'
const VIEWS: View[] = ['grouped', 'name', 'time', 'dependencies']
const VIEW_KEY = 'job-runner.jobs-view'

/** A line of the list: a group heading or a job (indented below the job that starts it as follow-up). */
interface Row { key: string, header?: string, definition?: Definition, depth: number, when?: FollowUp['when'] }

/** Next scheduled run first, unscheduled jobs last by name. */
const byTime = (a: Definition, b: Definition): number =>
  (a.nextRun ?? Infinity) - (b.nextRun ?? Infinity) || a.name.localeCompare(b.name)

/** The lines of a view. */
const rows = (definitions: Definition[], view: View): Row[] => {
  const job = (definition: Definition, depth = 0, when?: FollowUp['when'], key = definition.id): Row => ({ key, definition, depth, when })
  if (view === 'name') return [...definitions].sort((a, b) => a.name.localeCompare(b.name)).map((d) => job(d))
  if (view === 'time') return [...definitions].sort(byTime).map((d) => job(d))
  if (view === 'grouped') {
    const sorted = [...definitions].sort(byGroup)
    const grouped = sorted.some((d) => d.group !== '')
    return sorted.flatMap((d, index) => [
      ...(grouped && d.group !== sorted[index - 1]?.group ? [{ key: `group-${d.group}`, header: d.group, depth: 0 }] : []),
      job(d)
    ])
  }
  // dependencies: jobs nobody starts as follow-up by time, their follow-ups below (a job started by
  // several jobs appears below each of them; cycles end at the job that is already on the path)
  const byId = new Map(definitions.map((d) => [d.id, d]))
  const followUps = new Set(definitions.flatMap((d) => d.next.filter((next) => next.job !== d.id).map((next) => next.job)))
  const result: Row[] = []
  const shown = new Set<string>()
  const add = (definition: Definition, depth: number, path: string[], when?: FollowUp['when']): void => {
    shown.add(definition.id)
    result.push(job(definition, depth, when, [...path, definition.id].join('/')))
    for (const next of definition.next) {
      const child = byId.get(next.job)
      if (child !== undefined && !path.includes(child.id) && child.id !== definition.id && depth < 10) add(child, depth + 1, [...path, definition.id], next.when)
    }
  }
  const sorted = [...definitions].sort(byTime)
  sorted.filter((d) => !followUps.has(d.id)).forEach((d) => { add(d, 0, []) })
  sorted.filter((d) => !shown.has(d.id)).forEach((d) => { add(d, 0, []) }) // only in cycles
  return result
}

/** All jobs, by group: start them (job_runner_execute), create/edit/delete them (job_runner_define). */
export const JobsPage: React.FC = () => {
  const { t } = useTranslation()
  const message = useMessage()
  const [definitions, setDefinitions] = useState<Definition[]>()
  const [permissions, setPermissions] = useState<Permissions>({ execute: false, define: false, admin: false })
  const [editing, setEditing] = useState<Definition>()
  const [starting, setStarting] = useState<Definition>()
  const [error, setError] = useState<string>()
  const [view, setView] = useState<View>(() => { const saved = localStorage.getItem(VIEW_KEY) as View; return VIEWS.includes(saved) ? saved : 'grouped' })
  const errorText = useErrorText()
  const changeView = (selected: View): void => { setView(selected); localStorage.setItem(VIEW_KEY, selected) }

  const load = useCallback(() => {
    request<{ definitions: Definition[], permissions: Permissions }>('/definitions')
      .then((data) => {
        setDefinitions(data.definitions)
        setPermissions(data.permissions)
        setError(undefined)
        window.dispatchEvent(new CustomEvent(DEFINITIONS_CHANGED, { detail: data.definitions }))
      })
      .catch((e: Error) => { setError(errorText(e)) })
  }, [])
  useEffect(load, [load])

  const file = useRef<HTMLInputElement>(null)
  const importFile = (selected?: File): void => {
    if (selected === undefined) return
    selected.text()
      .then((text) => request<{ imported: string[], unknown: string[] }>('/definitions/import', 'POST', JSON.parse(text)))
      .then(({ imported, unknown }) => {
        void message.success(t('job-runner.imported', { names: imported.join(', ') }))
        if (unknown.length > 0) void message.warning(t('job-runner.import-unknown', { names: unknown.join(', ') }), 10)
        load()
      })
      .catch((e: Error) => { void message.error(e instanceof SyntaxError ? t('job-runner.error.import-invalid') : errorText(e)) })
      .finally(() => { if (file.current !== null) file.current.value = '' })
  }

  const remove = (definition: Definition): void => {
    request(`/definitions/${definition.id}`, 'DELETE').then(load).catch((e: Error) => { void message.error(errorText(e)) })
  }

  return (
    <Content loading={ definitions === undefined && error === undefined } style={ { display: 'flex', flexDirection: 'column', height: '100%' } }>
      <Toolbar justify="space-between" position="top">
        <div style={ { display: 'flex', gap: 8, alignItems: 'center' } }>
          { permissions.define && <Button onClick={ () => { setEditing(EMPTY_DEFINITION) } } type="primary">{ t('job-runner.new-job') }</Button> }
          <Action icon="refresh" onClick={ load } title={ t('job-runner.reload') } />
          <Segmented
            onChange={ (selected) => { changeView(selected as View) } }
            options={ VIEWS.map((item) => ({ value: item, label: t(`job-runner.view.${item}`) })) }
            value={ view }
          />
        </div>
        { permissions.define && (
          <Button icon={ <Icon value="upload-import" /> } onClick={ () => { file.current?.click() } } style={ { opacity: 0.65 } } type="text">{ t('job-runner.import') }</Button>
        ) }
        <input accept=".json,application/json" onChange={ (e) => { importFile(e.target.files?.[0]) } } ref={ file } style={ { display: 'none' } } type="file" />
      </Toolbar>
      <div style={ { flex: 1, overflow: 'auto', padding: 16 } }>
        { error !== undefined && <Alert message={ error } showIcon type="error" /> }
        { definitions?.length === 0 && <Alert message={ t('job-runner.no-jobs') } showIcon type="info" /> }
        { definitions !== undefined && definitions.length > 0 && (
          <table style={ { borderCollapse: 'collapse', width: '100%' } }>
            <thead>
              <tr>
                <th style={ head }>{ t('job-runner.field.name') }</th>
                <th style={ head }>{ t('job-runner.field.command') }</th>
                <th style={ head }>{ t('job-runner.field.description') }</th>
                <th style={ head }>{ t('job-runner.field.next-run') }</th>
                <th style={ head } />
              </tr>
            </thead>
            <tbody>
              { rows(definitions, view).map(({ key, header, definition, depth, when }) => header !== undefined
                ? (
                  <tr key={ key }>
                    <td colSpan={ 5 } style={ { ...cell, fontWeight: 600, padding: '8px 12px', background: 'rgba(0, 0, 0, 0.06)', borderLeft: '3px solid rgba(0, 0, 0, 0.35)' } }>
                      <Icon value="folder" /> { header === '' ? t('job-runner.no-group') : header }
                    </td>
                  </tr>
                  )
                : definition !== undefined && (
                  <tr key={ key } style={ definition.active ? undefined : { opacity: 0.55 } }>
                    <td style={ { ...cell, fontWeight: 600, paddingLeft: 8 + depth * 24 } }>
                      { depth > 0 && <span style={ { opacity: 0.5, marginRight: 6 } }>↳</span> }
                      { definition.name }
                      { when !== undefined && <Tag style={ { marginLeft: 8, fontWeight: 400 } }>{ t(`job-runner.next.${when}`) }</Tag> }
                      { !definition.active && <Tag style={ { marginLeft: 8 } }>{ t('job-runner.inactive') }</Tag> }
                      { definition.readOnly && <Tag style={ { marginLeft: 8 } } title={ t('job-runner.read-only-hint') }>{ t('job-runner.read-only') }</Tag> }
                    </td>
                    <td style={ cell }>
                      <code>{ `${definition.command} ${definition.arguments}`.trim() }</code>
                      { definition.inputClass !== '' && <div style={ { fontSize: 12, opacity: 0.7 } }>{ t('job-runner.input', { class: definition.inputClass }) }</div> }
                    </td>
                    <td style={ { ...cell, whiteSpace: 'pre-wrap' } }>{ definition.description }</td>
                    <td style={ { ...cell, whiteSpace: 'nowrap' } }>{ definition.nextRun != null ? formatTime(definition.nextRun) : '' }</td>
                    <td style={ { ...cell, whiteSpace: 'nowrap', textAlign: 'right' } }>
                      { definition.canExecute === true && <Action icon="play" onClick={ () => { setStarting(definition) } } title={ t('job-runner.start') } /> }
                      { permissions.define && !definition.readOnly && <Action icon="edit" onClick={ () => { setEditing(definition) } } title={ t('job-runner.edit') } /> }
                      { permissions.define && (
                        <Action
                          icon="copy"
                          onClick={ () => { setEditing({ ...definition, id: '', name: t('job-runner.copy-name', { name: definition.name }), readOnly: false, shortcut: false }) } }
                          title={ t('job-runner.copy') }
                        />
                      ) }
                      { permissions.define && <Action href={ `${API}/definitions/${definition.id}/export` } icon="export" title={ t('job-runner.export') } /> }
                      { permissions.define && !definition.readOnly && (
                        <Popconfirm onConfirm={ () => { remove(definition) } } title={ t('job-runner.delete-confirm', { name: definition.name }) }>
                          <Action danger icon="trash" title={ t('job-runner.delete') } />
                        </Popconfirm>
                      ) }
                    </td>
                  </tr>
                  )) }
            </tbody>
          </table>
        ) }
      </div>
      { starting !== undefined && (
        <StartModal canDefine={ permissions.define && !starting.readOnly } definition={ starting } onClose={ () => { setStarting(undefined) } } />
      ) }
      { editing !== undefined && (
        <DefinitionModal
          definition={ editing }
          onClose={ (saved) => { setEditing(undefined); if (saved) load() } }
        />
      ) }
    </Content>
  )
}
