import React, { useState } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Button, Checkbox, DatePicker, Input, InputNumber, Select, useMessage } from '@pimcore/studio-ui-bundle/components'
import { SelectionType, useElementSelector } from '@pimcore/studio-ui-bundle/modules/element'
import { API, ApiError, REQUEST_HEADERS, type Parameter, useErrorText } from './shared'

/** definition: the job the start form is for (uploads belong to it); none in the job editor (default values). */
type Props = { parameter: Parameter, value: unknown, onChange: (value: unknown) => void, definition?: string }

const text = (value: unknown): string => value === null || value === undefined ? '' : String(value)

/** Element (id) or folder (path) chosen in Studio's element selector. */
const ElementInput: React.FC<Props> = ({ parameter, value, onChange }) => {
  const { t } = useTranslation()
  const field = parameter.input!
  const folder = field.type === 'folder'
  const type = field.elementType ?? 'object'
  const [shown, setShown] = useState<string>()
  const { open } = useElementSelector({
    selectionType: SelectionType.Single,
    areas: { asset: type === 'asset', document: type === 'document', object: type === 'object' },
    config: { objects: { allowedClasses: field.classes, allowedTypes: folder ? ['folder'] : undefined }, assets: { allowedTypes: folder ? ['folder'] : undefined }, documents: { allowedTypes: folder ? ['folder'] : undefined } },
    onFinish: ({ items }) => {
      const item = items[0]
      if (item === undefined) return
      setShown(item.data.fullpath)
      onChange(folder ? item.data.fullpath : item.data.id)
    }
  })
  const current = text(value)
  return (
    <div style={ { display: 'flex', gap: 8 } }>
      <Input
        onChange={ (e) => { setShown(undefined); onChange(e.target.value) } }
        placeholder={ t(folder ? 'job-runner.hint.folder' : 'job-runner.hint.element') }
        suffix={ shown !== undefined && !folder ? <span style={ { opacity: 0.6 } }>{ shown }</span> : undefined }
        value={ current }
      />
      <Button onClick={ open }>{ t('job-runner.choose') }</Button>
    </div>
  )
}

/** Upload of a file; the value is the token the server returned. */
const FileInput: React.FC<Props> = ({ parameter, value, onChange, definition }) => {
  const { t } = useTranslation()
  const message = useMessage()
  const errorText = useErrorText()
  const [uploading, setUploading] = useState(false)
  const types = parameter.input?.fileTypes ?? []
  const accept = types.length === 0 ? undefined : types.map((type) => `.${type}`).join(',')
  const upload = (file?: File): void => {
    if (file === undefined) return
    const body = new FormData()
    body.append('file', file)
    setUploading(true)
    const query = definition === undefined || definition === '' ? '' : `?definition=${encodeURIComponent(definition)}&parameter=${encodeURIComponent(parameter.name)}`
    fetch(`${API}/uploads${query}`, { method: 'POST', credentials: 'same-origin', headers: REQUEST_HEADERS, body })
      .then(async (response) => {
        const data = await response.json() as { token?: string, message?: string, params?: Record<string, string> }
        if (!response.ok || data.token === undefined) throw new ApiError(data.message ?? `HTTP ${response.status}`, data.params)
        onChange(data.token)
      })
      .catch((e: Error) => { void message.error(errorText(e)) })
      .finally(() => { setUploading(false) })
  }
  return (
    <div style={ { display: 'flex', gap: 8, alignItems: 'center' } }>
      <input accept={ accept } disabled={ uploading } onChange={ (e) => { upload(e.target.files?.[0]) } } type="file" />
      { text(value) !== '' && <span>{ t('job-runner.uploaded', { name: text(value).split('/').pop() ?? '' }) }</span> }
    </div>
  )
}

/** Field of the start form: by the command's #[JobParameter], else flag / list / text. */
export const ParameterInput: React.FC<Props> = (props) => {
  const { parameter, value, onChange } = props
  const field = parameter.input ?? { type: 'text' }
  if (parameter.type === 'flag') {
    return <Checkbox checked={ value === true } onChange={ (e) => { onChange(e.target.checked) } } />
  }
  if (field.options !== undefined) {
    return (
      <Select
        allowClear={ !parameter.required }
        mode={ parameter.type === 'array' ? 'multiple' : undefined }
        onChange={ (selected: unknown) => { onChange(selected ?? null) } }
        optionFilterProp="label"
        options={ field.options }
        showSearch
        style={ { width: '100%' } }
        value={ parameter.type === 'array' ? (Array.isArray(value) ? value : []) : (text(value) === '' ? undefined : text(value)) }
      />
    )
  }
  if (parameter.type === 'array') {
    return (
      <Select
        mode="tags"
        onChange={ (items: string[]) => { onChange(items) } }
        open={ false }
        style={ { width: '100%' } }
        tokenSeparators={ [','] }
        value={ Array.isArray(value) ? value as string[] : [] }
      />
    )
  }
  switch (field.type) {
    case 'number':
      return <InputNumber max={ field.max } min={ field.min } onChange={ (v) => { onChange(v ?? null) } } value={ text(value) === '' ? null : Number(value) } />
    case 'date':
      return <DatePicker onChange={ (v) => { onChange(v ?? null) } } outputFormat="YYYY-MM-DD" outputType="dateString" value={ text(value) === '' ? undefined : text(value) } />
    case 'element':
    case 'folder':
      return <ElementInput { ...props } />
    case 'file':
      return <FileInput { ...props } />
    default:
      return <Input onChange={ (e) => { onChange(e.target.value) } } value={ text(value) } />
  }
}
