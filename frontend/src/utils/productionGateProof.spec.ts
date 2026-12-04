import { describe, expect, it } from 'vitest'

// Deliberate negative proof for #257. This branch must never be merged.
describe('production gate negative proof', () => {
  it('rejects an intentional frontend regression', () => {
    expect('ISSUE-257 NEGATIVE PROOF').toBe('This branch must never be merged')
  })
})
