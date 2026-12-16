import assert from 'node:assert/strict'
import { existsSync, readFileSync, readdirSync } from 'node:fs'
import { parse } from '@vue/compiler-sfc'
import ts from 'typescript'

// Test what Nuxt actually registered, including directories added by third-party modules.
for (const [file, allowed] of [
  ['components', /^components\/(ui|layout|navigation)\/.+\.vue$/],
  ['imports', /^composables\/[^/]+$/],
]) {
  const declarations = readFileSync(`.nuxt/${file}.d.ts`, 'utf8')
  const sources = [...declarations.matchAll(/['"]\.\.\/app\/([^'"]+)['"]/g)]
  assert.ok(sources.length, 'Missing generated ' + file)
  for (const [, path] of sources) assert.match(path, allowed, 'Unexpected auto-import: ' + path)
}

for (const dir of readdirSync('app/features', { withFileTypes: true })) {
  assert.ok(
    dir.isDirectory() && existsSync(`app/features/${dir.name}/index.ts`),
    `Expected app/features/${dir.name}/index.ts`,
  )
}

for (const file of readdirSync('app', { recursive: true })) {
  if (!/\.(vue|[cm]?[jt]sx?)$/.test(file) || /\.(test|spec)\./.test(file)) continue
  const source = readFileSync('app/' + file, 'utf8')
  const sfc = file.endsWith('.vue') ? parse(source, { filename: file }).descriptor : null
  const code = sfc ? [sfc.script?.content, sfc.scriptSetup?.content].join('\n') : source
  const ast = ts.createSourceFile(file, code, ts.ScriptTarget.Latest, false, ts.ScriptKind.TS)
  // dependency-cruiser cannot resolve a module name assembled at runtime.
  function visit(node) {
    if (ts.isCallExpression(node)) {
      if (
        node.expression.kind === ts.SyntaxKind.ImportKeyword ||
        (ts.isIdentifier(node.expression) && node.expression.text === 'require')
      ) {
        assert.ok(
          node.arguments[0] && ts.isStringLiteralLike(node.arguments[0]),
          file + ': use a literal module specifier',
        )
      }
      assert.ok(
        !node.expression.getText(ast).startsWith('import.meta.glob'),
        file + ': use explicit imports',
      )
    }
    ts.forEachChild(node, visit)
  }
  visit(ast)
  if (!file.startsWith('pages/')) continue
  assert.ok(
    sfc?.scriptSetup && !sfc.script && !sfc.styles.length,
    file + ': move UI into features/',
  )
  const screens = new Set()
  for (const statement of ast.statements) {
    if (ts.isImportDeclaration(statement)) {
      assert.match(
        statement.moduleSpecifier.text,
        /^(#imports|~\/features\/[a-z][a-z0-9-]*)$/,
        file,
      )
      const bindings = statement.importClause?.namedBindings
      assert.ok(bindings && ts.isNamedImports(bindings), file + ': use named imports')
      for (const binding of bindings.elements) {
        if (statement.moduleSpecifier.text === '#imports')
          assert.equal(binding.name.text, 'definePageMeta')
        else screens.add(binding.name.text)
      }
    } else {
      assert.ok(
        ts.isExpressionStatement(statement) &&
          ts.isCallExpression(statement.expression) &&
          statement.expression.expression.getText(ast) === 'definePageMeta',
        file + ': move logic into features/',
      )
    }
  }
  if (file !== 'pages/index.vue') {
    const roots = sfc.template?.ast.children.filter((child) => child.type === 1)
    assert.ok(
      roots?.length === 1 &&
        !roots[0].children.length &&
        screens.size === 1 &&
        screens.has(roots[0].tag) &&
        roots[0].props.every((prop) => prop.type === 6),
      file + ': render one feature screen',
    )
  }
}
console.log('Nuxt auto-imports, routes and module entries checked')
