import assert from 'node:assert/strict'
import { test } from 'node:test'
import { frame } from './studio-window.mjs'

const id = '4194308'
const find = () => id
const settle = async () => {}
const stale = (kind = 'Window', code = 3, value = id) => Object.assign(new Error('probe failed'), {
  status: 1,
  stderr: Buffer.from(`X11Error { error_kind: ${kind}, error_code: ${code}, sequence: 1, bad_value: ${value}, minor_opcode: 0 }`),
})

test('an old XID can disappear on focus or capture during reload', async () => {
  for (const command of ['focus', 'shot']) {
    const probe = action => {
      if (action === command) throw command === 'focus' ? stale() : stale('Drawable', 9)
    }
    assert.equal(await frame(find, probe, settle, true), undefined)
    await assert.rejects(frame(find, probe, settle, false), /probe failed/)
  }
  const pixels = Buffer.from('new window')
  assert.deepEqual(await frame(find, () => pixels, settle, true), { id, pixels })
})

test('discard a capture if window identity changes before or after it', async () => {
  for (const sequence of [[id, ''], [id, id, '123']]) {
    assert.equal(await frame(() => sequence.shift(), () => Buffer.from('old'), settle, true), undefined)
    assert.equal(sequence.length, 0)
  }
})

test('unexpected X11 and process errors remain fatal', async () => {
  for (const error of [stale('Window', 3, '1'), stale('Window', 9), stale('Match', 8),
    Object.assign(stale(), { status: 137 }), new Error('missing probe')]) {
    await assert.rejects(frame(find, () => { throw error }, settle, true), caught => caught === error)
  }
})
