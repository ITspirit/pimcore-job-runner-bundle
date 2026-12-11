import React, { useEffect, useRef, useState } from 'react'
import { container as studioContainer } from '@pimcore/studio-ui-bundle'
import { serviceIds, useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Dropdown, Icon, IconButton } from '@pimcore/studio-ui-bundle/components'
import { byGroup } from './jobs-page'
import { DEFINITIONS_CHANGED, type Definition, type Permissions, request, START_JOB, type StartJob, startJob, type Target, useOpenJobRunner } from './shared'
import { StartModal } from './start-modal'

// Studio's main navigation registry - only what is used here (not exported as type by the SDK).
interface MainNavRegistry {
  registerMainNavItem: (item: Record<string, unknown>) => void
  unregisterMainNavItem: (path: string) => void
}

const ROOT = 'JobRunner'

/** Path segment of a name (the navigation splits paths at "/"). */
const segment = (name: string): string => name.split('/').join('-')

let registered: string[] = []

/** An entry of the Job Runner menu: a page, a group of shortcut jobs or a job. */
interface MenuEntry { key: string, label: string, icon: string, translate: boolean, onClick?: () => void, children?: MenuEntry[] }

/**
 * The Job Runner menu: its three pages, then the shortcut jobs the user may
 * start, by group - ungrouped ones in "Others" when there are groups, else
 * directly below the pages.
 */
const menu = (definitions: Definition[], open: (target: Target) => void): MenuEntry[] => {
  const pages: MenuEntry[] = (['overview', 'jobs', 'runs'] as const).map((tab, index) => ({
    key: `page-${tab}`, label: `job-runner.${tab}`, icon: ['dashboard', 'list', 'history'][index], translate: true, onClick: () => { open({ tab }) }
  }))
  const shortcuts = definitions.filter((definition) => definition.shortcut && definition.canExecute === true).sort(byGroup)
  const job = (definition: Definition): MenuEntry => ({ key: definition.id, label: definition.name, icon: 'play', translate: false, onClick: () => { startJob({ id: definition.id }) } })
  if (!shortcuts.some((definition) => definition.group !== '')) return [...pages, ...shortcuts.map(job)]
  const groups = [...new Set(shortcuts.map((definition) => definition.group))] // byGroup: ungrouped last
  return [...pages, ...groups.map((group) => ({
    key: `group-${group}`,
    label: group === '' ? 'job-runner.others' : group,
    icon: 'folder',
    translate: group === '',
    children: shortcuts.filter((definition) => definition.group === group).map(job)
  }))]
}

/** The menu in the main navigation: "Job Runner" > page | group > job. */
const registerNavigation = (entries: MenuEntry[]): void => {
  const nav = studioContainer.get<MainNavRegistry>(serviceIds.mainNavRegistry)
  for (const path of registered.reverse()) nav.unregisterMainNavItem(path)
  registered = []
  const add = (entry: MenuEntry, parent: string, order: number): void => {
    const path = `${parent}/${segment(entry.key)}`
    const onClick = entry.onClick
    nav.registerMainNavItem({
      path,
      label: entry.label,
      icon: entry.icon,
      order,
      ...(onClick === undefined ? {} : { useCustomMainNavItem: () => ({ name: entry.label, onClick }) })
    })
    registered.push(path)
    entry.children?.forEach((child, index) => { add(child, path, index) })
  }
  // Between Studio's own sections and "System" (order 800).
  nav.registerMainNavItem({ path: ROOT, label: 'job-runner.menu', icon: 'automation', order: 700 })
  registered.push(ROOT)
  entries.forEach((entry, index) => { add(entry, ROOT, index) })
}

/** The definitions at startup - one request for both sidebar entries (rejected without job_runner_view). */
interface Initial { definitions: Definition[], permissions: Permissions, sidebarIcons: { left: boolean, right: boolean } }
let initial: Promise<Initial> | undefined
const loadInitial = async (): Promise<Initial> => await (initial ??= request<Initial>('/definitions'))

/** Icon in the right sidebar above the logo (only with job_runner_view, unless switched off): opens the overview. */
export const RightSidebarEntry: React.FC = () => {
  const { t } = useTranslation()
  const open = useOpenJobRunner()
  const [allowed, setAllowed] = useState(false)
  useEffect(() => { loadInitial().then((data) => { setAllowed(data.sidebarIcons.right) }).catch(() => {}) }, [])
  if (!allowed) return null

  return (
    <IconButton
      icon={ { value: 'automation' } }
      onClick={ () => { open({ tab: 'overview' }) } }
      tooltip={ { title: t('job-runner.menu'), placement: 'left' } }
      type="text"
    />
  )
}

/**
 * Left sidebar entry below the search (only with job_runner_view): the Job
 * Runner menu (pages, shortcut jobs by group; icon switchable off by
 * job_runner.sidebar_icons.left), the same in the main navigation, kept up
 * to date; opens the start dialog of jobs (START_JOB) - also without icon.
 */
export const SidebarEntry: React.FC = () => {
  const { t } = useTranslation()
  const open = useOpenJobRunner()
  const [definitions, setDefinitions] = useState<Definition[]>()
  const [permissions, setPermissions] = useState<Permissions>()
  const [icon, setIcon] = useState(true)
  const [starting, setStarting] = useState<{ definition: Definition, selection?: number[] }>()
  const current = useRef<Definition[]>([])

  useEffect(() => {
    loadInitial()
      .then((data) => { setDefinitions(data.definitions); setPermissions(data.permissions); setIcon(data.sidebarIcons.left) })
      .catch(() => {}) // no job_runner_view: no entry
    const changed = (e: Event): void => { setDefinitions((e as CustomEvent<Definition[]>).detail) }
    const start = (e: Event): void => {
      const { id, selection } = (e as CustomEvent<StartJob>).detail
      const definition = current.current.find((item) => item.id === id)
      setStarting(definition === undefined ? undefined : { definition, selection })
    }
    window.addEventListener(DEFINITIONS_CHANGED, changed)
    window.addEventListener(START_JOB, start)
    return () => {
      window.removeEventListener(DEFINITIONS_CHANGED, changed)
      window.removeEventListener(START_JOB, start)
    }
  }, [])
  const entries = definitions === undefined ? [] : menu(definitions, open)
  useEffect(() => {
    current.current = definitions ?? []
    if (definitions !== undefined) registerNavigation(entries)
  }, [definitions])

  if (definitions === undefined) return null

  const item = (entry: MenuEntry): Record<string, unknown> => ({
    key: entry.key,
    label: entry.translate ? t(entry.label) : entry.label,
    icon: <Icon value={ entry.icon } />,
    ...(entry.onClick === undefined ? {} : { onClick: entry.onClick }),
    ...(entry.children === undefined ? {} : { children: entry.children.map(item) })
  })
  const items = entries.map(item)
  const pages = items.filter((entry) => String(entry.key).startsWith('page-'))
  const jobs = items.filter((entry) => !String(entry.key).startsWith('page-'))

  return (
    <>
      { icon && (
        <Dropdown menu={ { items: [...pages, ...(jobs.length > 0 ? [{ type: 'divider' as const, key: 'divider' }, ...jobs] : [])] as never } } placement="bottomLeft" trigger={ ['click'] }>
          <IconButton
            icon={ { value: 'automation' } }
            tooltip={ { title: t('job-runner.menu'), placement: 'right' } }
            type="text"
          />
        </Dropdown>
      ) }
      { starting !== undefined && (
        <StartModal canDefine={ permissions?.define === true && !starting.definition.readOnly } definition={ starting.definition } onClose={ () => { setStarting(undefined) } } selection={ starting.selection } />
      ) }
    </>
  )
}
