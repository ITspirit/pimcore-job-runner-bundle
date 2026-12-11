import { AbstractMessageHandler, type AbstractMercureMessage } from '@pimcore/studio-ui-bundle/modules/global-message-bus'

/** Sent by the server at the end of every run (RunNotifier::RUN_ENDED). */
export const RUN_ENDED = 'job-runner.run-ended'

/** Detail of the browser event "job-runner:run-ended". */
export interface RunEnded { run: number, definition: string | null, state: string, owner: number | null }

/**
 * Passes the end of a run on as browser event, for own scripts:
 * window.addEventListener('job-runner:run-ended', (e) => { ... e.detail.run ... })
 */
export class RunEndedHandler extends AbstractMessageHandler {
  getId (): string {
    return 'job-runner-run-ended'
  }

  shouldHandle (message: AbstractMercureMessage): boolean {
    return (message.payload as { type?: string } | null)?.type === RUN_ENDED
  }

  async handleMessage (message: AbstractMercureMessage): Promise<void> {
    const { run, definition, state, owner } = message.payload as RunEnded
    window.dispatchEvent(new CustomEvent<RunEnded>('job-runner:run-ended', { detail: { run, definition, state, owner } }))
  }
}
