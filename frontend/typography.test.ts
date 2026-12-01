import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

const frontendRoot = dirname(fileURLToPath(import.meta.url))
const read = (relativePath: string) => readFileSync(resolve(frontendRoot, relativePath), 'utf8')

describe('portal typography', () => {
  it('uses one Inter-based font stack in the global CSS', () => {
    const css = read('src/index.css')

    expect(css).toContain("--font: 'Inter', ui-sans-serif, system-ui")

    const families = [...css.matchAll(/font-family:\s*([^;]+);/g)].map((match) => match[1].trim())
    expect(families.every((family) => family === 'var(--font)' || family === 'inherit')).toBe(true)
  })

  it('maps every Tailwind font utility to the same stack', () => {
    const config = read('tailwind.config.js')

    expect(config).toMatch(/const fontStack = \[/)
    expect(config).toMatch(/sans:\s*fontStack/)
    expect(config).toMatch(/mono:\s*fontStack/)
    expect(config).not.toMatch(/ui-monospace|SFMono-Regular|Menlo|Consolas/)
  })

  it('loads all weights used by the portal from one font request', () => {
    const html = read('index.html')

    expect(html).toContain('family=Inter:wght@400;500;600;700;800;900')
  })
})
