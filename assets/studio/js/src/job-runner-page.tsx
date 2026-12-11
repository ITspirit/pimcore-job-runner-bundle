import React, { useState } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Tabs } from '@pimcore/studio-ui-bundle/components'
import { JobsPage } from './jobs-page'
import { OverviewPage } from './overview-page'
import { RunsPage } from './runs-page'
import { type Tab, type Target, useNavigationTarget } from './shared'

/** The Job Runner tab: overview, jobs and runs as sub tabs (also opened at a sub tab / run, see useOpenJobRunner). */
export const JobRunnerPage: React.FC = () => {
  const { t } = useTranslation()
  const [tab, setTab] = useState<Tab>('overview')
  const [run, setRun] = useState<number>()
  const go = (target: Target): void => { setTab(target.tab); setRun(target.run) }
  useNavigationTarget(go)

  return (
    <Tabs
      activeKey={ tab }
      fullHeight
      items={ [
        { key: 'overview', label: t('job-runner.overview'), children: <OverviewPage onNavigate={ go } /> },
        { key: 'jobs', label: t('job-runner.jobs'), children: <JobsPage /> },
        { key: 'runs', label: t('job-runner.runs'), children: <RunsPage run={ run } /> }
      ] }
      onChange={ (key) => { setTab(key as Tab) } }
    />
  )
}
