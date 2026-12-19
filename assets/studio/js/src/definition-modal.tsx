import React, { useEffect, useState } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Alert, Badge, Button, Checkbox, Icon, Input, InputNumber, Modal, Select, Tabs, TextArea, Tooltip } from '@pimcore/studio-ui-bundle/components'
import { type Access, type Context, type Definition, type FollowUp, type Logger, type Override, type RunEndState, type Schedule, type Parameter, cell, head, parameterLabel, request, useErrorText } from './shared'
import { ParameterInput } from './parameter-input'
import { CronHint } from './cron-hint'
import { LoggersEditor } from './loggers'

interface Command { name: string, description: string, type: 'command' | 'job' | 'shell' | 'webhook' | 'message' }
interface Recipient { id: number, type: 'user' | 'role', name: string }

type EditorTab = 'general' | 'inputs' | 'triggers' | 'execution' | 'loggers' | 'access'

/** Tab of the field a save error (translation key) is about. */
const ERROR_TABS: Record<string, EditorTab> = {
  'job-runner.error.class-unknown': 'inputs',
  'job-runner.error.cron-invalid': 'triggers',
  'job-runner.error.schedule-incomplete': 'triggers',
  'job-runner.error.context-parameter': 'triggers',
  'job-runner.error.follow-up-unknown': 'execution',
  'job-runner.error.selection-job-only': 'triggers',
  'job-runner.error.email-invalid': 'loggers',
  'job-runner.error.email-missing': 'loggers',
  'job-runner.error.log-channel': 'loggers'
}

/** Heading of a section with its explanation behind an (i). */
const Section: React.FC<{ title: string, help: string }> = ({ title, help }) => {
  const { t } = useTranslation()
  return (
    <h4 style={ { display: 'flex', alignItems: 'center', gap: 6, margin: '16px 0 4px' } }>
      { t(`job-runner.section.${title}`) }
      <Tooltip title={ t(`job-runner.help.${help}`) }><span style={ { display: 'inline-flex', cursor: 'help', opacity: 0.6 } }><Icon value="info-circle" /></span></Tooltip>
    </h4>
  )
}

/** How the value of a parameter is determined - opened on demand. */
const ValueOrder: React.FC = () => {
  const { t } = useTranslation()
  const [open, setOpen] = useState(false)
  return (
    <div style={ { marginBottom: 8 } }>
      <Button icon={ <Icon value="info-circle" /> } onClick={ () => { setOpen(!open) } } style={ { padding: 0 } } type="link">{ t('job-runner.value-order.title') }</Button>
      { open && (
        <Alert
          description={ (
            <ol style={ { margin: 0, paddingLeft: 18 } }>
              { ['default', 'start', 'fixed', 'arguments'].map((step) => <li key={ step }>{ t(`job-runner.value-order.${step}`) }</li>) }
            </ol>
          ) }
          showIcon
          type="info"
        />
      ) }
    </div>
  )
}

/** Loggers of a new job: the starter gets a Studio notification (as without any configured). */
const DEFAULT_LOGGERS: Logger[] = [{ type: 'notification', states: [], level: 'info', stop: false, stopStates: [], starter: true, recipients: [] }]

const RUN_END_STATES: RunEndState[] = ['finished', 'finished_with_errors', 'failed', 'cancelled']

export const EMPTY_DEFINITION: Definition = {
  id: '',
  name: '',
  command: '',
  arguments: '',
  description: '',
  parameters: {},
  presets: [],
  inputClass: '',
  schedule: { cron: '', enabled: false, preset: '', input: null },
  active: true,
  cleanup: { states: [], days: 30, keep: 3 },
  maxParallel: 1,
  timeout: 0,
  loggers: DEFAULT_LOGGERS,
  access: { view: [], execute: [] },
  readOnly: false,
  context: { types: [], classes: [], parameter: '' },
  next: [],
  group: '',
  shortcut: false,
  selection: { enabled: false, classes: [] }
}

/**
 * Editor of a definition: name, command (only allowed ones), fixed
 * arguments, description, input class and - per argument/option of the
 * command - label, default value and "fixed" (not asked at start);
 * execution limits, schedule and notification.
 */
export const DefinitionModal: React.FC<{ definition: Definition, onClose: (saved: boolean) => void }> = ({ definition, onClose }) => {
  const { t } = useTranslation()
  const errorText = useErrorText()
  const [value, setValue] = useState(definition)
  const [commands, setCommands] = useState<Command[]>([])
  const [classes, setClasses] = useState<string[]>([])
  const [parameters, setParameters] = useState<Parameter[]>([])
  const [recipients, setRecipients] = useState<Recipient[]>([])
  const [channels, setChannels] = useState<string[]>([])
  const [jobs, setJobs] = useState<Array<{ id: string, name: string, group: string }>>([])
  const [inputs, setInputs] = useState<Array<{ id: number, path: string }>>([])
  const [error, setError] = useState<string>()
  const [saving, setSaving] = useState(false)
  const [tab, setTab] = useState<EditorTab>('general')

  useEffect(() => {
    request<Command[]>('/commands').then(setCommands).catch((e: Error) => { setError(errorText(e)) })
    request<string[]>('/classes').then(setClasses).catch((e: Error) => { setError(errorText(e)) })
    request<Recipient[]>('/recipients').then(setRecipients).catch((e: Error) => { setError(errorText(e)) })
    request<string[]>('/log-channels').then(setChannels).catch(() => { setChannels([]) })
    request<{ definitions: Definition[] }>('/definitions').then((data) => { setJobs(data.definitions) }).catch((e: Error) => { setError(errorText(e)) })
  }, [])
  // Input objects for the schedule: only of a saved job (they live in its folder).
  useEffect(() => {
    if (value.id === '' || value.inputClass === '' || value.inputClass !== definition.inputClass) { setInputs([]); return }
    request<{ inputs: Array<{ id: number, path: string }> }>(`/definitions/${value.id}/form`)
      .then((form) => { setInputs(form.inputs) })
      .catch(() => { setInputs([]) })
  }, [value.inputClass])
  useEffect(() => {
    if (value.command === '') { setParameters([]); return }
    request<Parameter[]>(`/commands/parameters?command=${encodeURIComponent(value.command)}`)
      .then(setParameters)
      .catch((e: Error) => { setError(errorText(e)) })
  }, [value.command])

  const save = (): void => {
    setSaving(true)
    setError(undefined)
    const path = value.id === '' ? '/definitions' : `/definitions/${value.id}`
    // only job classes run for selections - switched to another command, the setting goes
    const jobClass = commands.find((command) => command.name === value.command)?.type === 'job'
    request(path, value.id === '' ? 'POST' : 'PUT', jobClass ? value : { ...value, selection: { ...value.selection, enabled: false } })
      .then(() => { onClose(true) })
      .catch((e: Error) => { setError(errorText(e)); setTab(ERROR_TABS[e.message] ?? tab); setSaving(false) })
  }

  const field = (key: keyof Definition) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>): void => { setValue({ ...value, [key]: e.target.value }) }
  const override = (name: string, change: Override): void => {
    setValue({ ...value, parameters: { ...value.parameters, [name]: { ...value.parameters[name], ...change } } })
  }
  const schedule = (change: Partial<Schedule>): void => { setValue({ ...value, schedule: { ...value.schedule, ...change } }) }
  const context = (change: Partial<Context>): void => { setValue({ ...value, context: { ...value.context, ...change } }) }
  const followUp = (index: number, change?: Partial<FollowUp>): void => {
    setValue({ ...value, next: change === undefined ? value.next.filter((_, i) => i !== index) : value.next.map((next, i) => i === index ? { ...next, ...change } : next) })
  }
  const unresolvedAccess = [...(value.accessUnresolved?.view ?? []), ...(value.accessUnresolved?.execute ?? [])]
  const access = (change: Partial<Access>): void => { setValue({ ...value, access: { ...value.access, ...change } }) }
  const principals = recipients.map((r) => ({ value: r.id, label: `${r.name}${r.type === 'role' ? ` (${t('job-runner.role')})` : ''}` }))
  const label = (key: string, hint?: string): React.ReactNode => (
    <div style={ { margin: '12px 0 4px' } }>
      <strong>{ t(`job-runner.field.${key}`) }</strong>
      { hint !== undefined && <div style={ { fontSize: 12, opacity: 0.7 } }>{ hint }</div> }
    </div>
  )

  const isCommand = (commands.find((command) => command.name === value.command)?.type ?? 'command') === 'command'
  const isJobClass = commands.find((command) => command.name === value.command)?.type === 'job'
  const tabs: Array<{ key: EditorTab, set: boolean, children: React.ReactNode }> = [
    {
      key: 'general',
      set: true,
      children: (
        <>
          { label('name') }
          <Input onChange={ field('name') } value={ value.name } />
          { label('command', t('job-runner.hint.command')) }
          <Select
            onChange={ (command: string) => { setValue({ ...value, command }) } }
            optionFilterProp="label"
            options={ commands.map((command) => ({ value: command.name, label: `${command.name} - ${command.description}` })) }
            showSearch
            style={ { width: '100%' } }
            value={ value.command === '' ? undefined : value.command }
          />
          { label('description') }
          <TextArea onChange={ field('description') } rows={ 2 } value={ value.description } />
          <div style={ { display: 'flex', gap: 24, alignItems: 'flex-end' } }>
            <div style={ { flex: 1 } }>
              { label('group', t('job-runner.hint.group')) }
              <Input list="job-runner-groups" onChange={ field('group') } value={ value.group } />
              <datalist id="job-runner-groups">
                { [...new Set(jobs.map((job) => job.group).filter((group) => group !== ''))].sort().map((group) => <option key={ group } value={ group } />) }
              </datalist>
            </div>
            <div style={ { flex: 1, paddingBottom: 6 } }>
              <Checkbox checked={ value.shortcut } onChange={ (e) => { setValue({ ...value, shortcut: e.target.checked }) } }>
                { t('job-runner.field.shortcut') }
              </Checkbox>
              <div style={ { fontSize: 12, opacity: 0.7 } }>{ t('job-runner.hint.shortcut') }</div>
            </div>
          </div>
          <div style={ { marginTop: 16 } }>
            <Checkbox checked={ value.active } onChange={ (e) => { setValue({ ...value, active: e.target.checked }) } }>{ t('job-runner.field.active') }</Checkbox>
            <div style={ { fontSize: 12, opacity: 0.7 } }>{ t('job-runner.hint.active') }</div>
          </div>
        </>
      )
    },
    {
      key: 'inputs',
      set: value.inputClass !== '' || value.arguments !== '' || Object.keys(value.parameters).length > 0,
      children: (
        <>
          <ValueOrder />
          { label('input-class', t('job-runner.hint.input-class')) }
          <Select
            allowClear
            onChange={ (inputClass?: string) => { setValue({ ...value, inputClass: inputClass ?? '' }) } }
            options={ classes.map((name) => ({ value: name, label: name })) }
            placeholder={ t('job-runner.input-form') }
            showSearch
            style={ { width: '100%' } }
            value={ value.inputClass === '' ? undefined : value.inputClass }
          />
          { parameters.length > 0 && (
            <>
              { label('parameters', t(value.inputClass === '' ? 'job-runner.hint.parameters' : 'job-runner.hint.parameters-input-class')) }
              <table style={ { borderCollapse: 'collapse', width: '100%' } }>
                <thead>
                  <tr>
                    <th style={ head }>{ t('job-runner.field.parameter') }</th>
                    <th style={ head }>{ t('job-runner.field.label') }</th>
                    <th style={ head }>{ t('job-runner.field.value') }</th>
                    <th style={ head }>{ t('job-runner.field.fixed') }</th>
                  </tr>
                </thead>
                <tbody>
                  { parameters.map((parameter) => {
                    const current = value.parameters[parameter.name] ?? {}
                    return (
                      <tr key={ parameter.name }>
                        <td style={ cell }>
                          <code>{ parameterLabel(parameter) }</code>{ parameter.required && ' *' }
                          <div style={ { fontSize: 12, opacity: 0.7 } }>{ parameter.description }</div>
                        </td>
                        <td style={ cell }>
                          <Input onChange={ (e) => { override(parameter.name, { label: e.target.value }) } } value={ current.label ?? '' } />
                        </td>
                        <td style={ { ...cell, minWidth: 200 } }>
                          <ParameterInput onChange={ (v) => { override(parameter.name, { value: v }) } } parameter={ parameter } value={ current.value ?? parameter.default } />
                        </td>
                        <td style={ { ...cell, textAlign: 'center' } }>
                          <Checkbox checked={ current.fixed === true } onChange={ (e) => { override(parameter.name, { fixed: e.target.checked }) } } />
                        </td>
                      </tr>
                    )
                  }) }
                </tbody>
              </table>
            </>
          ) }
          { isCommand && (
            <>
              { label('arguments', t('job-runner.hint.arguments')) }
              <Input onChange={ field('arguments') } placeholder="--limit=100 &quot;--title=a b&quot;" value={ value.arguments } />
            </>
          ) }
        </>
      )
    },
    {
      key: 'triggers',
      set: value.schedule.enabled || value.context.types.length > 0 || (isJobClass && value.selection.enabled),
      children: (
        <>
          <Section help="schedule" title="schedule" />
          <Checkbox checked={ value.schedule.enabled } onChange={ (e) => { schedule({ enabled: e.target.checked }) } }>{ t('job-runner.field.schedule-enabled') }</Checkbox>
          { label('cron', t('job-runner.field.cron-help')) }
          <CronHint onChange={ (cron) => { schedule({ cron }) } } value={ value.schedule.cron } />
          { value.inputClass === ''
            ? (
              <>
                { label('schedule-preset', t(value.presets.length === 0 ? 'job-runner.hint.schedule-preset-none' : 'job-runner.hint.schedule-preset')) }
                <Select
                  onChange={ (preset: string) => { schedule({ preset }) } }
                  options={ [{ value: '', label: t('job-runner.default-values') }, ...value.presets.map((preset) => ({ value: preset.name, label: preset.name }))] }
                  style={ { width: '100%' } }
                  value={ value.schedule.preset }
                />
              </>
              )
            : (
              <>
                { label('schedule-input') }
                <Select
                  allowClear
                  onChange={ (input?: number) => { schedule({ input: input ?? null }) } }
                  optionFilterProp="label"
                  options={ inputs.map((input) => ({ value: input.id, label: input.path })) }
                  showSearch
                  style={ { width: '100%' } }
                  value={ value.schedule.input ?? undefined }
                />
              </>
              ) }
          <Section help="context" title="context" />
          <Checkbox.Group
            onChange={ (types) => { context({ types: types as Context['types'] }) } }
            options={ (['object', 'asset', 'document'] as const).map((type) => ({ value: type, label: t(`job-runner.context.${type}`) })) }
            value={ value.context.types }
          />
          { value.context.types.length > 0 && (
            <>
              { label('context-parameter') }
              <Select
                onChange={ (parameter: string) => { context({ parameter }) } }
                options={ parameters.map((parameter) => ({ value: parameter.name, label: parameterLabel(parameter) })) }
                style={ { width: '100%' } }
                value={ value.context.parameter === '' ? undefined : value.context.parameter }
              />
              { value.context.types.includes('object') && (
                <>
                  { label('context-classes') }
                  <Select
                    mode="multiple"
                    onChange={ (classes: string[]) => { context({ classes }) } }
                    options={ classes.map((name) => ({ value: name, label: name })) }
                    placeholder={ t('job-runner.all-classes') }
                    style={ { width: '100%' } }
                    value={ value.context.classes }
                  />
                </>
              ) }
            </>
          ) }
          <Section help="selection" title="selection" />
          { !isJobClass && <div style={ { fontSize: 12, opacity: 0.7, marginBottom: 4 } }>{ t('job-runner.hint.selection-job-only') }</div> }
          <Checkbox checked={ isJobClass && value.selection.enabled } disabled={ !isJobClass } onChange={ (e) => { setValue({ ...value, selection: { ...value.selection, enabled: e.target.checked } }) } }>
            { t('job-runner.field.selection') }
          </Checkbox>
          { isJobClass && value.selection.enabled && (
            <>
              { label('selection-classes') }
              <Select
                mode="multiple"
                onChange={ (selected: string[]) => { setValue({ ...value, selection: { ...value.selection, classes: selected } }) } }
                options={ classes.map((name) => ({ value: name, label: name })) }
                placeholder={ t('job-runner.all-classes') }
                style={ { width: '100%' } }
                value={ value.selection.classes }
              />
            </>
          ) }
        </>
      )
    },
    {
      key: 'execution',
      set: value.maxParallel !== 1 || value.timeout !== 0 || value.next.length > 0 || value.cleanup.days !== 30 || value.cleanup.keep !== 3 || value.cleanup.states.length > 0,
      children: (
        <>
          <Section help="execution" title="execution" />
          <div style={ { display: 'flex', gap: 24 } }>
            <div>
              { label('max-parallel') }
              <InputNumber min={ 0 } onChange={ (v) => { setValue({ ...value, maxParallel: Number(v ?? 0) }) } } value={ value.maxParallel } />
            </div>
            <div>
              { label('timeout') }
              <InputNumber min={ 0 } onChange={ (v) => { setValue({ ...value, timeout: Number(v ?? 0) }) } } value={ value.timeout } />
            </div>
          </div>
          <Section help="next" title="next" />
          { value.next.map((next, index) => (
            <div key={ index } style={ { display: 'flex', gap: 8, alignItems: 'center', marginBottom: 8 } }>
              <Select
                onChange={ (job: string) => { followUp(index, { job }) } }
                optionFilterProp="label"
                options={ jobs.map((job) => ({ value: job.id, label: job.name })) }
                showSearch
                style={ { flex: '1 1 320px', minWidth: 260, maxWidth: 480 } }
                value={ next.job === '' ? undefined : next.job }
              />
              <Select
                onChange={ (when: FollowUp['when']) => { followUp(index, { when }) } }
                options={ (['success', 'error', 'always'] as const).map((when) => ({ value: when, label: t(`job-runner.next.${when}`) })) }
                style={ { width: 170 } }
                value={ next.when }
              />
              <Checkbox checked={ next.passValues } onChange={ (e) => { followUp(index, { passValues: e.target.checked }) } }>{ t('job-runner.next.pass-values') }</Checkbox>
              <Button onClick={ () => { followUp(index) } } type="link">{ t('job-runner.remove') }</Button>
            </div>
          )) }
          <Button onClick={ () => { setValue({ ...value, next: [...value.next, { job: '', when: 'success', passValues: false }] }) } }>{ t('job-runner.next.add') }</Button>
          <Section help="cleanup" title="cleanup" />
          { label('cleanup-states') }
          <Checkbox.Group
            onChange={ (states) => { setValue({ ...value, cleanup: { ...value.cleanup, states: states as RunEndState[] } }) } }
            options={ RUN_END_STATES.map((state) => ({ value: state, label: t(`job-runner.state.${state}`) })) }
            value={ value.cleanup.states }
          />
          <div style={ { fontSize: 12, opacity: 0.7 } }>{ t('job-runner.logger.states-hint') }</div>
          <div style={ { display: 'flex', gap: 24 } }>
            <div>
              { label('cleanup-days', t('job-runner.hint.cleanup-days')) }
              <InputNumber min={ 0 } onChange={ (v) => { setValue({ ...value, cleanup: { ...value.cleanup, days: Number(v ?? 0) } }) } } value={ value.cleanup.days } />
            </div>
            <div>
              { label('cleanup-keep', t('job-runner.hint.cleanup-keep')) }
              <InputNumber min={ 0 } onChange={ (v) => { setValue({ ...value, cleanup: { ...value.cleanup, keep: Number(v ?? 0) } }) } } value={ value.cleanup.keep } />
            </div>
          </div>
        </>
      )
    },
    {
      key: 'loggers',
      set: JSON.stringify(value.loggers) !== JSON.stringify(DEFAULT_LOGGERS),
      children: (
        <>
          <Section help="loggers" title="loggers" />
          <LoggersEditor channels={ channels } onChange={ (loggers) => { setValue({ ...value, loggers }) } } principals={ principals } value={ value.loggers } />
        </>
      )
    },
    {
      key: 'access',
      set: value.access.view.length > 0 || value.access.execute.length > 0,
      children: (
        <>
          <Section help="access" title="access" />
          { unresolvedAccess.length > 0 && <Alert message={ t('job-runner.access-unresolved', { names: unresolvedAccess.join(', ') }) } showIcon style={ { marginBottom: 12 } } type="warning" /> }
          { label('access-execute', t('job-runner.hint.access-execute')) }
          <Select
            mode="multiple"
            onChange={ (ids: number[]) => { access({ execute: ids }) } }
            optionFilterProp="label"
            options={ principals }
            placeholder={ t('job-runner.access-everyone') }
            style={ { width: '100%' } }
            value={ value.access.execute }
          />
          { label('access-view', t('job-runner.hint.access-view')) }
          <Select
            mode="multiple"
            onChange={ (ids: number[]) => { access({ view: ids }) } }
            optionFilterProp="label"
            options={ principals }
            placeholder={ t('job-runner.access-everyone') }
            style={ { width: '100%' } }
            value={ value.access.view }
          />
        </>
      )
    }
  ]

  return (
    <Modal
      okButtonProps={ { loading: saving, disabled: value.name.trim() === '' || value.command === '' } }
      okText={ t('job-runner.save') }
      onCancel={ () => { onClose(false) } }
      onOk={ save }
      open
      size="XL"
      title={ t(value.id === '' ? 'job-runner.new-job' : 'job-runner.edit-job') }
    >
      { error !== undefined && <Alert message={ error } showIcon style={ { marginBottom: 8 } } type="error" /> }
      <Tabs
        activeKey={ tab }
        items={ tabs.map((item) => ({
          key: item.key,
          label: <Badge dot={ item.set && item.key !== 'general' } offset={ [6, 0] }>{ t(`job-runner.tab.${item.key}`) }</Badge>,
          children: <div style={ { minHeight: 420 } }>{ item.children }</div>
        })) }
        onChange={ (key) => { setTab(key as EditorTab) } }
      />
    </Modal>
  )
}
