import React, { useState } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Card, Checkbox, Dropdown, DropdownButton, Icon, Input, Select, TextArea } from '@pimcore/studio-ui-bundle/components'
import { Action, type LogLevel, type Logger, type LoggerType, type RunEndState } from './shared'

const TYPES: LoggerType[] = ['notification', 'email', 'console', 'application_logger', 'monolog']
const STATES: RunEndState[] = ['finished', 'finished_with_errors', 'failed', 'cancelled']
const LEVELS: LogLevel[] = ['info', 'warning', 'error']
const ICONS: Record<LoggerType, string> = { notification: 'notification-unread', email: 'mail', console: 'code', application_logger: 'application-logger', monolog: 'file' }

/** A new block of the type, with the fields of its type. */
const create = (type: LoggerType): Logger => ({
  type,
  states: [],
  level: 'info',
  stop: false,
  stopStates: [],
  ...(type === 'notification' ? { starter: true, recipients: [] } : {}),
  ...(type === 'email' ? { to: [], subject: '', headline: '', text: '' } : {}),
  ...(type === 'monolog' ? { channel: 'job_runner' } : {})
})

/**
 * The loggers of a job as blocks in their order (drag or arrows to move):
 * when each one reacts (run states, minimum level), whether the following
 * ones are skipped, and the fields of its type.
 */
export const LoggersEditor: React.FC<{
  value: Logger[]
  onChange: (loggers: Logger[]) => void
  principals: Array<{ value: number, label: string }>
  channels: string[]
}> = ({ value, onChange, principals, channels }) => {
  const { t } = useTranslation()
  const [dragged, setDragged] = useState<number>()
  const [grabbed, setGrabbed] = useState<number>() // dragging starts at the handle only - inputs stay selectable
  const change = (index: number, patch: Partial<Logger>): void => { onChange(value.map((logger, i) => i === index ? { ...logger, ...patch } : logger)) }
  const move = (from: number, to: number): void => {
    if (to < 0 || to >= value.length || from === to) return
    const loggers = [...value]
    loggers.splice(to, 0, ...loggers.splice(from, 1))
    onChange(loggers)
  }
  const states = (value: RunEndState[], onChange: (states: RunEndState[]) => void): React.ReactNode => (
    <>
      <Checkbox.Group
        onChange={ (states) => { onChange(states as RunEndState[]) } }
        options={ STATES.map((state) => ({ value: state, label: t(`job-runner.state.${state}`) })) }
        value={ value }
      />
      <div style={ { fontSize: 12, opacity: 0.7 } }>{ t('job-runner.logger.states-hint') }</div>
    </>
  )
  const label = (key: string): React.ReactNode => <div style={ { margin: '10px 0 4px' } }><strong>{ t(`job-runner.logger.${key}`) }</strong></div>

  return (
    <>
      { value.map((logger, index) => (
        <div
          draggable={ grabbed === index }
          key={ index }
          onDragEnd={ () => { setGrabbed(undefined); setDragged(undefined) } }
          onDragOver={ (e) => { e.preventDefault() } }
          onDragStart={ () => { setDragged(index) } }
          onDrop={ () => { if (dragged !== undefined) move(dragged, index); setDragged(undefined); setGrabbed(undefined) } }
          style={ { marginBottom: 12, opacity: dragged === index ? 0.5 : 1 } }
        >
          <Card
            extra={ (
              <>
                <Action disabled={ index === 0 } icon="move-up" onClick={ () => { move(index, index - 1) } } title={ t('job-runner.logger.up') } />
                <Action disabled={ index === value.length - 1 } icon="move-down" onClick={ () => { move(index, index + 1) } } title={ t('job-runner.logger.down') } />
                <Action danger icon="trash" onClick={ () => { onChange(value.filter((_, i) => i !== index)) } } title={ t('job-runner.remove') } />
              </>
            ) }
            size="small"
            title={ (
              <span style={ { display: 'inline-flex', gap: 8, alignItems: 'center' } }>
                <span onMouseDown={ () => { setGrabbed(index) } } onMouseUp={ () => { setGrabbed(undefined) } } style={ { display: 'inline-flex', cursor: 'grab' } } title={ t('job-runner.logger.drag') }>
                  <Icon value="drag-option" />
                </span>
                <Icon value={ ICONS[logger.type] } />
                { t(`job-runner.logger.type.${logger.type}`) }
              </span>
            ) }
          >
            { label('states') }
            { states(logger.states, (states) => { change(index, { states }) }) }
            { label('level') }
            <Select
              onChange={ (level: LogLevel) => { change(index, { level }) } }
              options={ LEVELS.map((level) => ({ value: level, label: t(`job-runner.logger.level.${level}`) })) }
              style={ { width: 200 } }
              value={ logger.level }
            />

            { logger.type === 'notification' && (
              <>
                <div style={ { marginTop: 12 } }>
                  <Checkbox checked={ logger.starter === true } onChange={ (e) => { change(index, { starter: e.target.checked }) } }>{ t('job-runner.logger.starter') }</Checkbox>
                </div>
                { label('recipients') }
                <Select
                  mode="multiple"
                  onChange={ (recipients: number[]) => { change(index, { recipients }) } }
                  optionFilterProp="label"
                  options={ principals }
                  style={ { width: '100%' } }
                  value={ logger.recipients ?? [] }
                />
              </>
            ) }
            { logger.type === 'email' && (
              <>
                { label('to') }
                <Select
                  mode="tags"
                  onChange={ (to: string[]) => { change(index, { to }) } }
                  open={ false }
                  style={ { width: '100%' } }
                  tokenSeparators={ [',', ' ', ';'] }
                  value={ logger.to ?? [] }
                />
                { label('subject') }
                <Input onChange={ (e) => { change(index, { subject: e.target.value }) } } placeholder={ t('job-runner.logger.default-title') } value={ logger.subject ?? '' } />
                { label('headline') }
                <Input onChange={ (e) => { change(index, { headline: e.target.value }) } } placeholder={ t('job-runner.logger.default-title') } value={ logger.headline ?? '' } />
                { label('text') }
                <TextArea onChange={ (e) => { change(index, { text: e.target.value }) } } rows={ 3 } value={ logger.text ?? '' } />
                <div style={ { fontSize: 12, opacity: 0.7 } }>{ t('job-runner.logger.placeholders') }</div>
              </>
            ) }
            { logger.type === 'monolog' && (
              <>
                { label('channel') }
                <Select
                  onChange={ (channel: string) => { change(index, { channel }) } }
                  options={ channels.map((channel) => ({ value: channel, label: channel })) }
                  showSearch
                  style={ { width: 300 } }
                  value={ logger.channel }
                />
                <div style={ { fontSize: 12, opacity: 0.7 } }>{ t('job-runner.logger.channel-hint') }</div>
              </>
            ) }
            { (logger.type === 'console' || logger.type === 'application_logger') && (
              <div style={ { fontSize: 12, opacity: 0.7, marginTop: 8 } }>{ t(`job-runner.logger.hint.${logger.type}`) }</div>
            ) }
            <div style={ { marginTop: 16, paddingTop: 12, borderTop: '1px solid rgba(0, 0, 0, 0.06)' } }>
              <Checkbox checked={ logger.stop } onChange={ (e) => { change(index, { stop: e.target.checked }) } }>{ t('job-runner.logger.stop') }</Checkbox>
              { logger.stop && (
                <>
                  { label('stop-states') }
                  { states(logger.stopStates, (stopStates) => { change(index, { stopStates }) }) }
                </>
              ) }
            </div>
          </Card>
        </div>
      )) }
      <Dropdown menu={ { items: TYPES.map((type) => ({ key: type, label: t(`job-runner.logger.type.${type}`), icon: <Icon value={ ICONS[type] } />, onClick: () => { onChange([...value, create(type)]) } })) } }>
        <DropdownButton icon={ { value: 'new' } }>{ t('job-runner.logger.add') }</DropdownButton>
      </Dropdown>
    </>
  )
}
