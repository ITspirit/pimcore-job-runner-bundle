import { container as studioContainer, type IAbstractPlugin } from '@pimcore/studio-ui-bundle'
import { serviceIds } from '@pimcore/studio-ui-bundle/app'
import { type ComponentRegistry, componentConfig, contextMenuConfig, type ContextMenuRegistry } from '@pimcore/studio-ui-bundle/modules/app'
import { type GlobalMessageBus } from '@pimcore/studio-ui-bundle/modules/global-message-bus'
import { SelectionStart, treeElement, useSelectionJobMenu, useStartJobMenu } from './context-menu'
import { RunEndedHandler } from './run-ended-handler'
import { type ComponentType } from 'react'
import { JobRunnerPage } from './job-runner-page'
import { RightSidebarEntry, SidebarEntry } from './navigation'
import { JOB_RUNNER_WIDGET } from './shared'

// Studio service not exported as type by the SDK - only what is used here.
interface WidgetRegistry {
  registerWidget: (widget: { name: string, component: ComponentType }) => void
}

/**
 * Job Runner tab (overview, jobs, runs) opened from the left sidebar, job
 * shortcuts in the main navigation (see navigation.tsx); "Start job" in
 * element menus; browser event at the end of runs.
 */
export const JobRunnerPlugin: IAbstractPlugin = {
  name: 'JobRunner',

  onStartup () {
    studioContainer.get<GlobalMessageBus>(serviceIds.globalMessageBus).registerHandler(new RunEndedHandler())
  },

  onInit ({ container }) {
    const widgets = container.get<WidgetRegistry>(serviceIds.widgetManager)
    const contextMenus = container.get<ContextMenuRegistry>(serviceIds['App/ContextMenuRegistry/ContextMenuRegistry'])

    // "Start job" in the tree context menus and the editors' "..." menus.
    const menus: Array<[string, (props: any) => any]> = [
      [contextMenuConfig.dataObjectTree.name, ({ target, onComplete }) => useStartJobMenu(treeElement(target), onComplete)],
      [contextMenuConfig.assetTree.name, ({ target, onComplete }) => useStartJobMenu(treeElement(target), onComplete)],
      [contextMenuConfig.documentTree.name, ({ target, onComplete }) => useStartJobMenu(treeElement(target), onComplete)],
      [contextMenuConfig.dataObjectEditorToolbar.name, ({ target, onComplete }) => useStartJobMenu(target === undefined ? undefined : { type: 'object', id: target.id, className: target.className }, onComplete)],
      [contextMenuConfig.assetEditorToolbar.name, ({ target, onComplete }) => useStartJobMenu(target === undefined ? undefined : { type: 'asset', id: target.id }, onComplete)],
      [contextMenuConfig.documentEditorToolbar.name, ({ target, onComplete }) => useStartJobMenu(target === undefined ? undefined : { type: 'document', id: target.id }, onComplete)],
      // listing rows: jobs for the selection (job classes)
      [contextMenuConfig.dataObjectListGrid.name, ({ target }) => useSelectionJobMenu(target?.id === undefined ? undefined : Number(target.id))]
    ]
    for (const [slot, useMenuItem] of menus) {
      contextMenus.registerToSlot(slot, { name: 'job-runner-start', useMenuItem })
    }

    // "Start job" for the objects selected in a data object listing (job classes).
    const components = container.get<ComponentRegistry>(serviceIds['App/ComponentRegistry/ComponentRegistry'])
    components.registerToSlot(componentConfig.dataObject.listing.toolbar.left.name, { name: 'jobRunnerStart', priority: 200, component: SelectionStart })

    widgets.registerWidget({ name: JOB_RUNNER_WIDGET.component, component: JobRunnerPage })
    // Below the search (priority 200); renders nothing without job_runner_view.
    // Right sidebar, above the logo and subscription details (priority 100).
    components.registerToSlot(componentConfig.rightSidebar.slot.name, { name: 'jobRunner', priority: 90, component: RightSidebarEntry })
    components.registerToSlot(componentConfig.leftSidebar.slot.name, {
      name: 'jobRunner',
      priority: 300,
      component: SidebarEntry
    })
  }
}
