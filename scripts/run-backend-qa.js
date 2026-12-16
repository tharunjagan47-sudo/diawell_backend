const fs = require('fs')
const path = require('path')
const { spawnSync } = require('child_process')

const BACKEND_DIR = path.resolve(__dirname, '..')
const qaCandidates = [
  process.env.DIAWELL_QA_DIR,
  path.join(BACKEND_DIR, 'external', 'diawell123', 'testing'),
  path.resolve('C:\\Users\\SCAD LAB\\AndroidStudioProjects\\diawell123\\testing'),
]
const QA_DIR = qaCandidates.find((p) => p && fs.existsSync(path.join(p, 'package.json')))
if (!QA_DIR) {
  console.error('Could not locate DiaWell centralized testing directory. Set DIAWELL_QA_DIR.')
  process.exit(1)
}

const suites = [
  ['api', 'tests/api/**/*.test.js'],
  ['database', 'tests/database/**/*.test.js'],
  ['validation', 'tests/validation/**/*.test.js'],
  ['authentication', 'tests/authentication/**/*.test.js'],
  ['security', 'tests/security/**/*.test.js'],
  ['performance', 'tests/performance/**/*.test.js'],
  ['ai', 'tests/ai/**/*.test.js'],
]

const env = { ...process.env, BACKEND_DIR }
let exitCode = 0

for (const [key, glob] of suites) {
  console.log(`\n[DiaWell_backend QA] Running ${key}...`)
  const r = spawnSync(
    process.platform === 'win32' ? 'npx.cmd' : 'npx',
    [
      'mocha',
      `"${glob}"`,
      '--reporter',
      'mochawesome',
      '--reporter-options',
      `reportDir=reports/json/suites,reportFilename=${key},json=true,html=false,overwrite=true,quiet=true`,
    ],
    { cwd: QA_DIR, env, stdio: 'inherit', shell: true },
  )
  if ((r.status ?? 1) !== 0) exitCode = 1
}

spawnSync('node', ['scripts/generate-repo-reports.js'], { cwd: QA_DIR, env, stdio: 'inherit' })
console.log(`\n[DiaWell_backend QA] Report available at: ${path.join(BACKEND_DIR, 'reports', 'excel', 'BACKEND_TEST_REPORT.xlsx')}`)
process.exit(exitCode)
