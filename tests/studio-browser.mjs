// Browser and XTest driver for studio-browser.php. No access to a user profile.
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { readFileSync, writeFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { join } from 'node:path'
import { setTimeout as delay } from 'node:timers/promises'
import { frame } from './studio-window.mjs'

const require = createRequire(import.meta.url)
const { chromium } = require(process.env.SURFACE_PLAYWRIGHT || 'playwright')
const [home, evidence, version] = process.argv.slice(2)
const project = join(home, 'Моё приложение')
const entry = join(project, 'app.php')
const probe = (...args) => execFileSync(process.env.SURFACE_X11_PROBE, args.map(String), { maxBuffer: 8 << 20, stdio: 'pipe' })
const find = () => probe('find', 'My Surface App').toString().trim()
const browser = await chromium.launch({
  executablePath: process.env.SURFACE_CHROMIUM || '/usr/bin/chromium',
  headless: true,
  args: ['--disable-background-networking', '--disable-sync', '--no-first-run'],
})
const page = await browser.newPage({ viewport: { width: 1360, height: 920 }, locale: 'en-US' })
page.setDefaultTimeout(15000)
const requests = []
const errors = []
page.on('pageerror', error => errors.push(error.message))
const origin = 'http://127.0.0.1:8731'
await page.route('**/*', route => {
  if (new URL(route.request().url()).origin === origin) return route.continue()
  requests.push(route.request().resourceType())
  return route.abort()
})
const button = (name, scope = page) => scope.getByRole('button', { name, exact: true })
const modal = page.locator('dialog[open]')
const log = modal.locator('pre')
const capture = name => page.screenshot({ path: join(evidence, name + '.png') })
const close = () => button('Close', modal).click()
async function status(expected) {
  await modal.locator('p').filter({ hasText: new RegExp(`· ${expected}\\b`) }).first().waitFor({ timeout: 60000 })
  console.log((await modal.locator('p').first().innerText()).slice(0, 100))
}
async function waitFor(description, fn) {
  const end = Date.now() + 25000
  while (Date.now() < end) {
    const value = await fn()
    if (value) return value
    await delay(200)
  }
  throw new Error('Timed out: ' + description)
}
async function nativeScreen(name, title, count) {
  const image = join(evidence, name + '.png')
  return waitFor(name, async () => {
    const shot = await frame(find, probe, () => delay(200), name === 'reload')
    if (!shot) return
    execFileSync('magick', ['ppm:-', image], { input: shot.pixels })
    const crop = execFileSync('magick', [image, '-crop', '360x75+8+4', '+repage', '-resize', '300%', '-negate', 'png:-'])
    const text = execFileSync('tesseract', ['stdin', 'stdout', '--psm', '6'], { input: crop }).toString()
    if (text.toLowerCase().includes(title.toLowerCase()) && new RegExp(`Count:\\s*${count}\\b`).test(text)) return shot.id
  })
}
async function install(name, expected = 'succeeded') {
  await page.getByPlaceholder('surfacephp/device').fill(name)
  await button('Install plugin').click()
  await status(expected)
  if (expected === 'failed') await log.filter({ hasText: 'Unknown local package' }).waitFor()
  await close()
  if (expected === 'succeeded') {
    const installed = JSON.parse(readFileSync(join(project, 'vendor/composer/installed.json'), 'utf8')).packages
    const item = installed.find(item => item.name === name)
    assert(item?.version, 'Missing installed package ' + name)
    await page.locator('.row').filter({ hasText: name }).filter({ hasText: item.version }).first().waitFor()
  }
}
try {
  await page.goto(origin)
  await page.getByText('SDK ' + version, { exact: true }).waitFor()
  await capture('overview')
  await button('New project').click()
  await modal.locator('input[name="path"]').fill(project)
  await button('Create project', modal).click()
  await page.getByRole('heading', { name: 'Моё приложение' }).waitFor()
  const original = readFileSync(entry, 'utf8')
  await button('Plugins').click()
  await install('surfacephp/missing-test-package', 'failed')
  await install('surfacephp/device')
  if (process.env.SURFACE_STUDIO_TEST_PLUGIN) await install(process.env.SURFACE_STUDIO_TEST_PLUGIN)
  await capture('plugins')
  await button('Overview').click()
  await button('Open project').click()
  await button('Remove project').click()
  await button('Remove', modal).click()
  assert.equal(readFileSync(entry, 'utf8'), original)
  await button('Import').click()
  await modal.locator('input[name="path"]').fill(project)
  await button('Import project', modal).click()
  await page.getByRole('heading', { name: 'Моё приложение' }).waitFor()
  const device = original.replace("'Hello, SurfacePHP!'", "'Detected '.strtolower(\\Surface\\Device\\Device::info()['platform'])")
  assert.notEqual(original, device)
  writeFileSync(entry, '<?php syntax error here;')
  await button('Check project', page.locator('.panel.info')).click()
  await status('failed')
  await log.filter({ hasText: /syntax error|parse error/i }).waitFor()
  await capture('diagnostics')
  await close()
  writeFileSync(entry, device)
  writeFileSync(join(project, '.env.local'), 'EXAMPLE=local-only\n')
  await button('Check project', page.locator('.panel.info')).click()
  await status('succeeded')
  await log.filter({ hasText: /Detected linux/i }).waitFor()
  await capture('check')
  await close()
  await button('Run locally', page.locator('.panel.info')).click()
  await status('running')
  const window = await nativeScreen('initial', 'Detected linux', 0)
  const image = join(evidence, 'initial.png')
  // The template's white button label needs the opposite contrast from the
  // black text above. Inspect its own row before delivering the XTest click.
  const row = execFileSync('magick', [image, '-crop', '160x28+28+84', '+repage', '-resize', '300%', '-negate', 'png:-'])
  const words = execFileSync('tesseract', ['stdin', 'stdout', '--psm', '7', 'tsv'], { input: row }).toString()
  const label = words.split('\n').map(row => row.split('\t')).find(fields => fields[11]?.toLowerCase() === 'increment')
  assert(label, 'Increment button not visible')
  const x = 28 + Math.floor((+label[6] + label[8] / 2) / 3)
  const y = 84 + Math.floor((+label[7] + label[9] / 2) / 3)
  probe('click', window, x, y)
  writeFileSync(join(evidence, 'increment.json'), JSON.stringify([x, y]))
  await nativeScreen('click', 'Detected linux', 1)
  writeFileSync(entry, device.replace('Detected ', 'Updated '))
  await nativeScreen('reload', 'Updated linux', 1)
  await capture('running')
  await button('Stop task', modal).click()
  await status('cancelled')
  await waitFor('Native process exit', () => !find())
  await close()
  await button('Desktop build', page.locator('.panel.info')).click()
  await status('succeeded')
  await capture('built')
  const download = page.waitForEvent('download')
  await button('Download', modal).click()
  await (await download).saveAs(join(evidence, 'application.zip'))
  await close()
  await button('Builds').click()
  const format = page.getByRole('combobox', { name: 'Package format' })
  await format.waitFor()
  assert.equal(await format.inputValue(), '')
  assert.deepEqual(await format.locator('option').allTextContents(), ['ZIP', 'AppImage', 'FLATPAK', 'PACMAN', 'DEB', 'RPM'])
  await format.selectOption('deb')
  const target = page.locator('#build-target')
  await target.selectOption('android')
  await format.waitFor({ state: 'detached' })
  await target.selectOption('linux')
  await page.locator('#build-provider').selectOption('github')
  await format.waitFor({ state: 'detached' })
  await page.locator('#build-provider').selectOption('local')
  assert.equal(await format.inputValue(), 'deb')
  assert.equal(await modal.count(), 0)
  if (process.env.SURFACE_TEST_STUDIO_DEB === '1') {
    await button('Start build').click()
    await status('succeeded')
    const pending = page.waitForEvent('download')
    await button('Download', modal).click()
    const deb = await pending
    assert.match(deb.suggestedFilename(), /^build-\d+\.deb$/)
    await deb.saveAs(join(evidence, 'application.deb'))
  }
  assert.deepEqual(requests, [], 'Studio attempted external network access')
  assert.deepEqual(errors, [], 'Uncaught JavaScript error')
  console.log('Studio: offline create/import, plugin install, error recovery, live reload and ZIP download passed')
} catch (error) {
  await capture('failure')
  throw error
} finally {
  await browser.close()
}
