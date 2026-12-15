import React, { useCallback, useEffect, useState } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Alert, Button, Input, Modal, Popconfirm, Select, useMessage } from '@pimcore/studio-ui-bundle/components'
import { useElementHelper } from '@pimcore/studio-ui-bundle/modules/element'
import { type Definition, type Parameter, type Preset, parameterLabel, request, useErrorText } from './shared'
import { ParameterInput } from './parameter-input'

interface Input { id: number, path: string, published: boolean, modified: number }
interface Form {
  name: string
  description: string
  parameters: Parameter[]
  presets: Preset[]
  inputClass: string
  inputs: Input[]
}

const defaults = (parameters: Parameter[]): Record<string, unknown> =>
  Object.fromEntries(parameters.map((parameter) => [parameter.name, parameter.default]))

/**
 * Start dialog: the generated form of the command (with presets) or - for
 * jobs with an input class - the choice of the input object, which is
 * created and filled in Studio's object editor. With a selection (objects
 * selected in a listing) the job runs for these objects.
 */
export const StartModal: React.FC<{ definition: Pick<Definition, 'id' | 'name'>, canDefine: boolean, onClose: () => void, selection?: number[] }> = ({ definition, canDefine, onClose, selection }) => {
  const { t } = useTranslation()
  const message = useMessage()
  const errorText = useErrorText()
  const { openElement } = useElementHelper()
  const [form, setForm] = useState<Form>()
  const [values, setValues] = useState<Record<string, unknown>>({})
  const [preset, setPreset] = useState<string>()
  const [presetName, setPresetName] = useState('')
  const [input, setInput] = useState<number>()
  const [error, setError] = useState<string>()
  const [starting, setStarting] = useState(false)

  const load = useCallback(() => {
    request<Form>(`/definitions/${definition.id}/form`)
      .then((data) => { setForm(data); setError(undefined) })
      .catch((e: Error) => { setError(errorText(e)) })
  }, [definition.id])
  useEffect(load, [load])
  useEffect(() => { if (form !== undefined && preset === undefined) setValues(defaults(form.parameters)) }, [form])

  const choosePreset = (name?: string): void => {
    setPreset(name)
    setPresetName(name ?? '')
    const found = form?.presets.find((p) => p.name === name)
    setValues({ ...defaults(form?.parameters ?? []), ...(found?.values ?? {}) })
  }

  const savePreset = (): void => {
    request<Preset[]>(`/definitions/${definition.id}/presets`, 'POST', { name: presetName, values })
      .then((presets) => { setForm({ ...form!, presets }); setPreset(presetName); void message.success(t('job-runner.preset-saved')) })
      .catch((e: Error) => { setError(errorText(e)) })
  }

  const deletePreset = (): void => {
    request<Preset[]>(`/definitions/${definition.id}/presets/${encodeURIComponent(preset ?? '')}`, 'DELETE')
      .then((presets) => { setForm({ ...form!, presets }); choosePreset(undefined) })
      .catch((e: Error) => { setError(errorText(e)) })
  }

  const createInput = (): void => {
    request<{ id: number }>(`/definitions/${definition.id}/inputs`, 'POST')
      .then(({ id }) => { setInput(id); load(); void openElement({ id, type: 'data-object' }) })
      .catch((e: Error) => { setError(errorText(e)) })
  }

  const start = (): void => {
    setStarting(true)
    setError(undefined)
    request<{ run: number }>(`/definitions/${definition.id}/start`, 'POST', { ...(form?.inputClass === '' ? { values } : { input }), selection })
      .then(({ run }) => { void message.success(t('job-runner.started', { name: definition.name, run })); onClose() })
      .catch((e: Error) => { setError(errorText(e)); setStarting(false) })
  }

  const label = (text: string, hint?: string): React.ReactNode => (
    <div style={ { margin: '12px 0 4px' } }>
      <strong>{ text }</strong>
      { hint !== undefined && hint !== '' && <div style={ { fontSize: 12, opacity: 0.7 } }>{ hint }</div> }
    </div>
  )

  return (
    <Modal
      okButtonProps={ { loading: starting, disabled: form === undefined || (form.inputClass !== '' && input === undefined) } }
      okText={ t('job-runner.start') }
      onCancel={ onClose }
      onOk={ start }
      open
      size="L"
      title={ `${t('job-runner.start')}: ${definition.name}` }
    >
      { error !== undefined && <Alert message={ error } showIcon style={ { marginBottom: 8 } } type="error" /> }
      { form?.description !== undefined && form.description !== '' && <p style={ { whiteSpace: 'pre-wrap' } }>{ form.description }</p> }
      { selection !== undefined && <Alert message={ t('job-runner.selection-count', { count: selection.length }) } showIcon style={ { marginBottom: 8 } } type="info" /> }

      { form !== undefined && form.inputClass !== '' && (
        <>
          { label(t('job-runner.input', { class: form.inputClass }), t('job-runner.hint.input')) }
          <div style={ { display: 'flex', gap: 8 } }>
            <Select
              onChange={ (id: number) => { setInput(id) } }
              optionFilterProp="label"
              options={ form.inputs.map((item) => ({ value: item.id, label: item.path + (item.published ? '' : ` (${t('job-runner.unpublished')})`) })) }
              showSearch
              style={ { flex: 1 } }
              value={ input }
            />
            <Button disabled={ input === undefined } onClick={ () => { void openElement({ id: input!, type: 'data-object' }) } }>{ t('job-runner.open') }</Button>
            <Button onClick={ createInput }>{ t('job-runner.new-input') }</Button>
            <Button onClick={ load }>{ t('job-runner.reload') }</Button>
          </div>
        </>
      ) }

      { form !== undefined && form.inputClass === '' && (
        <>
          { (form.presets.length > 0 || canDefine) && label(t('job-runner.preset')) }
          { (form.presets.length > 0 || canDefine) && (
            <div style={ { display: 'flex', gap: 8 } }>
              <Select
                allowClear
                onChange={ choosePreset }
                options={ form.presets.map((p) => ({ value: p.name, label: p.name })) }
                placeholder={ t('job-runner.no-preset') }
                style={ { flex: 1 } }
                value={ preset }
              />
              { canDefine && (
                <>
                  <Input onChange={ (e) => { setPresetName(e.target.value) } } placeholder={ t('job-runner.preset-name') } style={ { width: 200 } } value={ presetName } />
                  <Button disabled={ presetName.trim() === '' } onClick={ savePreset }>{ t('job-runner.save-preset') }</Button>
                  <Popconfirm onConfirm={ deletePreset } title={ t('job-runner.delete-preset-confirm', { name: preset }) }>
                    <Button danger disabled={ preset === undefined }>{ t('job-runner.delete') }</Button>
                  </Popconfirm>
                </>
              ) }
            </div>
          ) }
          { form.parameters.length === 0 && <Alert message={ t('job-runner.no-parameters') } showIcon style={ { marginTop: 12 } } type="info" /> }
          { form.parameters.map((parameter) => (
            <div key={ parameter.name }>
              { label(parameterLabel(parameter) + (parameter.required ? ' *' : ''), parameter.description) }
              <ParameterInput
                definition={ definition.id }
                onChange={ (v) => { setValues({ ...values, [parameter.name]: v }) } }
                parameter={ parameter }
                value={ values[parameter.name] }
              />
            </div>
          )) }
        </>
      ) }
    </Modal>
  )
}
