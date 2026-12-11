import React, { useEffect, useState } from 'react'
import { useTranslation } from '@pimcore/studio-ui-bundle/app'
import { Input } from '@pimcore/studio-ui-bundle/components'
import cronstrue from 'cronstrue'
import 'cronstrue/locales/de'
import { formatTime, request } from './shared'

interface Check { cron: string, valid: boolean, next: number[] }

/**
 * Cron expression input; when filled (on open) and after leaving the field
 * the server checks it (the scheduler's own parser) and its meaning is shown
 * in words, with the next three times.
 */
export const CronHint: React.FC<{ value: string, onChange: (cron: string) => void }> = ({ value, onChange }) => {
  const { t, i18n } = useTranslation()
  const [check, setCheck] = useState<Check>()
  const run = (cron: string): void => {
    if (cron.trim() === '') { setCheck(undefined); return }
    request<Omit<Check, 'cron'>>(`/cron?expression=${encodeURIComponent(cron.trim())}`)
      .then((result) => { setCheck({ cron, ...result }) })
      .catch(() => { setCheck(undefined) })
  }
  useEffect(() => { run(value) }, [])

  let meaning = ''
  if (check?.valid === true) {
    try {
      meaning = cronstrue.toString(check.cron.trim(), { locale: i18n.language.startsWith('de') ? 'de' : 'en', use24HourTimeFormat: true })
    } catch {
      meaning = ''
    }
  }
  const outdated = check !== undefined && check.cron !== value

  return (
    <>
      <Input
        onBlur={ () => { run(value) } }
        onChange={ (e) => { onChange(e.target.value) } }
        onPressEnter={ () => { run(value) } }
        placeholder="0 3 * * *"
        status={ check?.valid === false && !outdated ? 'error' : undefined }
        value={ value }
      />
      { check !== undefined && !outdated && (
        <div style={ { fontSize: 12, marginTop: 4 } }>
          { check.valid
            ? (
              <>
                { meaning !== '' && <div><strong>{ meaning }</strong></div> }
                <div style={ { opacity: 0.7 } }>{ t('job-runner.cron.next', { times: check.next.map(formatTime).join(' · ') }) }</div>
              </>
              )
            : <div style={ { color: '#d9363e' } }>{ t('job-runner.cron.invalid') }</div> }
        </div>
      ) }
    </>
  )
}
