import React, { useEffect, useState } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Dropdown, DropdownButton, Icon, useMessage } from '@pimcore/studio-ui-bundle/components'
import { useClassDefinitionSelectionOptional } from '@pimcore/studio-ui-bundle/modules/data-object'
import { useRowSelectionOptional } from '@pimcore/studio-ui-bundle/modules/element'
import { type Context, DEFINITIONS_CHANGED, request, startJob, useErrorText } from './shared'

interface ContextJob { id: string, name: string, context: Context }
interface InputJob { id: string, name: string, inputClass: string }
interface SelectionJob { id: string, name: string, classes: string[] }
type ElementType = 'object' | 'asset' | 'document'

/** Jobs for menus, loaded once per page load ([] if not allowed). */
let contextJobs: Promise<ContextJob[]> | undefined
let inputJobs: Promise<InputJob[]> | undefined
let selectionJobs: Promise<SelectionJob[]> | undefined
const loadContextJobs = async (): Promise<ContextJob[]> => await (contextJobs ??= request<ContextJob[]>('/context-jobs').catch(() => []))
const loadSelectionJobs = async (): Promise<SelectionJob[]> => await (selectionJobs ??= request<SelectionJob[]>('/selection-jobs').catch(() => []))
// A job changed: menus load the jobs again.
window.addEventListener(DEFINITIONS_CHANGED, () => { contextJobs = inputJobs = selectionJobs = undefined })

/** Jobs offered for objects of the class selected in a listing - reloaded when jobs change. */
const useSelectionJobs = (className: string | undefined): SelectionJob[] => {
  const [jobs, setJobs] = useState<SelectionJob[]>([])
  useEffect(() => {
    const load = (): void => { void loadSelectionJobs().then(setJobs) }
    load()
    const reload = (): void => { setTimeout(load) } // after the cache was reset
    window.addEventListener(DEFINITIONS_CHANGED, reload)
    return () => { window.removeEventListener(DEFINITIONS_CHANGED, reload) }
  }, [])
  return jobs.filter((job) => job.classes.length === 0 || job.classes.includes(className ?? ''))
}
const loadInputJobs = async (): Promise<InputJob[]> => await (inputJobs ??= request<InputJob[]>('/input-jobs').catch(() => []))

/** Element of a menu: type, id, class (data objects). */
export interface MenuElement { type: ElementType, id: number, className?: string }

/**
 * "Start job" menu entry for an element: jobs offered in its context menu
 * (element id as their context parameter) and - for data objects - jobs
 * whose input class is the object's class (object as input). Starts at once
 * with the job's default values.
 */
export const useStartJobMenu = (element: MenuElement | undefined, onComplete?: () => void): any => {
  const { t } = useTranslation()
  const message = useMessage()
  const errorText = useErrorText()
  const [jobs, setJobs] = useState<ContextJob[]>([])
  const [inputs, setInputs] = useState<InputJob[]>([])

  useEffect(() => {
    void loadContextJobs().then(setJobs)
    if (element?.type === 'object') void loadInputJobs().then(setInputs)
  }, [])

  const offered = element === undefined
    ? []
    : jobs.filter((job) => job.context.types.includes(element.type) &&
      (element.type !== 'object' || job.context.classes.length === 0 || job.context.classes.includes(element.className ?? '')))
  const asInput = element === undefined ? [] : inputs.filter((job) => job.inputClass === element.className)

  const start = (job: { id: string, name: string }, body: unknown): void => {
    request<{ run: number }>(`/definitions/${job.id}/start`, 'POST', body)
      .then(({ run }) => { void message.success(t('job-runner.started', { name: job.name, run })) })
      .catch((e: Error) => { void message.error(errorText(e)) })
      .finally(() => onComplete?.())
  }

  const children = [
    ...offered.map((job) => ({ key: `job-runner-context-${job.id}`, label: job.name, onClick: () => { start(job, { element: { type: element!.type, id: element!.id } }) } })),
    ...asInput.map((job) => ({ key: `job-runner-input-${job.id}`, label: job.name, onClick: () => { start(job, { input: element!.id }) } }))
  ]

  return {
    key: 'job-runner-start',
    label: t('job-runner.start-job'),
    icon: <Icon value="play" />,
    hidden: children.length === 0,
    children
  }
}

/** Element of a tree node (Studio's elementType: data-object, asset, document). */
export const treeElement = (node: { id: string, elementType?: string, metaData?: any } | undefined): MenuElement | undefined => {
  if (node === undefined || node.elementType === undefined) return undefined
  const type = node.elementType === 'data-object' ? 'object' : node.elementType
  if (type !== 'object' && type !== 'asset' && type !== 'document') return undefined
  return { type, id: Number(node.id), className: node.metaData?.dataObject?.className }
}

/**
 * "Start job" in the toolbar of a data object listing: job classes offered
 * for the listing's class, started for the selected objects (ADR-0011).
 */
export const SelectionStart: React.FC = () => {
  const { t } = useTranslation()
  const rows = useRowSelectionOptional()
  const offered = useSelectionJobs(useClassDefinitionSelectionOptional()?.selectedClassDefinition?.name)
  const selection = Object.keys(rows?.selectedRows ?? {}).map(Number)
  if (rows === undefined || offered.length === 0) return null

  return (
    <Dropdown
      disabled={ selection.length === 0 }
      menu={ { items: offered.map((job) => ({ key: job.id, label: job.name, onClick: () => { startJob({ id: job.id, selection }) } })) } }
    >
      <DropdownButton icon={ { value: 'play' } }>{ t('job-runner.start-job') }</DropdownButton>
    </Dropdown>
  )
}

/**
 * "Start job" in the context menu of a listing row: for the selected objects
 * if the row is one of them, else for the row's object (ADR-0011).
 */
export const useSelectionJobMenu = (id: number | undefined): any => {
  const { t } = useTranslation()
  const rows = useRowSelectionOptional()
  const offered = useSelectionJobs(useClassDefinitionSelectionOptional()?.selectedClassDefinition?.name)
  const selected = Object.keys(rows?.selectedRows ?? {}).map(Number)
  const selection = id === undefined ? [] : selected.includes(id) ? selected : [id]

  return {
    key: 'job-runner-selection',
    label: t('job-runner.start-job'),
    icon: <Icon value="play" />,
    hidden: id === undefined || offered.length === 0,
    children: offered.map((job) => ({ key: `job-runner-selection-${job.id}`, label: job.name, onClick: () => { startJob({ id: job.id, selection }) } }))
  }
}
