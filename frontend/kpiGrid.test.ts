import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

const frontendRoot = dirname(fileURLToPath(import.meta.url))
const read = (relativePath: string) => readFileSync(resolve(frontendRoot, relativePath), 'utf8')

describe('Admin AI Insights KPI grid styling', () => {
  it('uses a single minmax(0, 1fr) grid with centered responsive column counts', () => {
    const component = read('src/pages/admin/AdminAiInsightsPage.tsx')
    const css = read('src/index.css')

    expect(component).toContain('className="admin-ai-kpi-section mx-auto w-full min-w-0"')
    expect(component).toContain('className="admin-ai-kpi-grid"')
    expect(component).not.toContain('grid-cols-2 sm:grid-cols-3')

    expect(css).toContain('.admin-ai-kpi-section')
    expect(css).toContain('container-type: inline-size')
    expect(css).toContain('grid-template-columns: minmax(0, 1fr)')
    expect(css).toContain('repeat(2, minmax(0, 1fr))')
    expect(css).toContain('repeat(4, minmax(0, 1fr))')
    expect(css).toContain('repeat(7, minmax(0, 1fr))')
  })
})
