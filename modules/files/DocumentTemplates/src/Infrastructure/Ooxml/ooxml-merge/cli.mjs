import {readFileSync} from 'node:fs'
import {merge} from './merge.mjs'

if (Number(process.versions.node.split('.')[0]) !== 26) process.exit(69)
const input = readFileSync('/work/job/merge.json')
try {
  const {parts, snapshot} = JSON.parse(input)
  process.stdout.write(JSON.stringify(merge(parts, snapshot)))
} catch {
  process.exitCode = 42
}
