import { copyFile, mkdir } from 'node:fs/promises'
import { fileURLToPath } from 'node:url'
import { build } from 'esbuild'

const root = fileURLToPath(new URL('../', import.meta.url))
await mkdir(new URL('../public/unified-crm/', import.meta.url), { recursive: true })
await build({
    absWorkingDir: root,
    entryPoints: { app: 'resources/unified-crm/ui.jsx', 'sales-email': 'resources/unified-crm/sales-email.jsx' },
    outdir: 'public/unified-crm',
    bundle: true,
    minify: true,
    target: 'es2022',
    define: { 'process.env.NODE_ENV': '"production"' },
})
await Promise.all([
    copyFile(new URL('../resources/unified-crm/style.css', import.meta.url),
        new URL('../public/unified-crm/style.css', import.meta.url)),
    ...['pdf.min.mjs', 'pdf.worker.min.mjs'].map(file => copyFile(
        new URL('../node_modules/pdfjs-dist/build/' + file, import.meta.url),
        new URL('../public/unified-crm/' + file.replace(/\.mjs$/, '.js'), import.meta.url),
    )),
])
