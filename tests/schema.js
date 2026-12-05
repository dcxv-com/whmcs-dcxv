// Validates every query of lib/api.php and the input shapes the module sends against api-my's schema (read-only, offline).
// Run: bun tests/schema.js  (needs an api-my checkout with node_modules at $DCXV_API_MY or ../api-my; skips without it)
import { readFileSync, readdirSync, existsSync } from 'fs'
import { join } from 'path'

const api = process.env.DCXV_API_MY || join(import.meta.dir, '../../api-my')
const gqlPath = join(api, 'node_modules/graphql')
if (!existsSync(gqlPath)) {
  console.log('skip: api-my/node_modules/graphql not installed')
  process.exit(0)
}
const { buildSchema, parse, validate, coerceInputValue } = require(gqlPath)

const def = readFileSync(join(api, 'schema.js'), 'utf8').match(/const defType = `([\s\S]*?)`/)[1]
const sdl = [def, ...readdirSync(join(api, 'SDL')).filter(f => f.endsWith('.gql')).map(f => readFileSync(join(api, 'SDL', f), 'utf8'))].join('\n')
const schema = buildSchema(sdl)

let bad = 0
const report = (name, err) => {
  if (err) bad++
  console.log(`${err ? 'FAIL' : 'ok  '} ${name}${err ? ': ' + err : ''}`)
}

const php = readFileSync(join(import.meta.dir, '../modules/servers/dcxv/lib/api.php'), 'utf8')
const ops = [...php.matchAll(/const (DCXV_[QM]_\w+) = '([^']+)'/g)]
if (ops.length < 9) report('query constants found', `only ${ops.length}`)
for (const [, name, q] of ops) {
  const errs = validate(schema, parse(q))
  report(name, errs.map(e => e.message).join(' | '))
}

const shape = (type, v) => {
  try {
    coerceInputValue(v, schema.getType(type))
    report(`${type} ${JSON.stringify(v)}`)
  } catch (e) {
    report(`${type} ${JSON.stringify(v)}`, e.message)
  }
}
shape('inpProdOrder', { type: 'cloud', vid: 19, cores: 2, ram: '6', hdd: '120', ip: 1, backup: 0, os: 'Ubuntu 24.04', oid: 101, hostname: 'vm1.example.com', price: 15.5, idem: 'whmcs-77-abcdef12' })
for (const inp of [{ blocked: true }, { blocked: false }, { upgrade: ['hdd', '200'] }, { cmd: 'START' }, { cmd: 'STOP' }, { cmd: 'RESET' },
  { cmd: 'REINSTALL', oid: 101, k8s: 'NONE' }, { cmd: 'KVM' }, { ip: '1.2.3.4', ptr: 'mail.example.com' }]) shape('inpProdSet', { id: 5001, ...inp })

console.log(`\n${bad ? bad + ' failed' : 'schema ok'}`)
process.exit(bad ? 1 : 0)
