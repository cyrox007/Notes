#!/usr/bin/env node
/**
 * Установка закреплённого по версии криптодвижка Matrix для браузера Notes.
 * Запускать при подготовке поставки; на HTTP-запросах npm не вызывается.
 * Не загружать SDK из внешнего CDN в браузер пользователя.
 */
import { execFileSync } from 'node:child_process';
import { cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createHash } from 'node:crypto';

const root = dirname(dirname(fileURLToPath(import.meta.url)));
const destination = join(root, 'modules/messenger/crypto/sdk');
const manifest = JSON.parse(readFileSync(join(root, 'modules/messenger/crypto/sdk-pins.json'), 'utf8'));
const packageName = manifest.package;
const pinnedVersion = manifest.version;
const files = manifest.sha256;
function verifyFiles(directory) {
    for (const [file, expected] of Object.entries(files)) {
        const path = join(directory, file);
        if (!existsSync(path) || createHash('sha256').update(readFileSync(path)).digest('hex') !== expected) {
            throw new Error('Файл криптодвижка не соответствует закреплённому SHA-256: ' + file);
        }
    }
}

function verifyBundle(directory) {
    verifyFiles(directory);
    const metadata = JSON.parse(readFileSync(join(directory, 'MANIFEST.json'), 'utf8'));
    if (metadata.package !== packageName || metadata.version !== pinnedVersion || metadata.integrity !== manifest.integrity || metadata.registry !== manifest.registry || !metadata.sha256 ||
        Object.keys(metadata.sha256).length !== Object.keys(files).length ||
        Object.entries(files).some(([file, hash]) => metadata.sha256[file] !== hash)) {
        throw new Error('Манифест не соответствует закреплённому комплекту Matrix');
    }
}

const args = process.argv.slice(2);
let temporary;
try {
    if (args[0] === '--verify' && args.length === 2) {
        verifyBundle(args[1]);
        process.stdout.write('Комплект Matrix ' + pinnedVersion + ' проверен.\n');
    } else if (args.length === 0) {
        temporary = mkdtempSync(join(tmpdir(), 'notes-e2ee-sdk-'));
        const [packed] = JSON.parse(execFileSync('npm', [
            'pack', '--json', '--ignore-scripts', '--registry=https://registry.npmjs.org/',
            '--pack-destination', temporary, packageName + '@' + pinnedVersion,
        ], { encoding: 'utf8', timeout: 120000 }));
        const tarball = join(temporary, packed.filename);
        const integrity = 'sha512-' + createHash('sha512').update(readFileSync(tarball)).digest('base64');
        if (packed.name !== packageName || packed.version !== pinnedVersion
            || packed.integrity !== manifest.integrity || integrity !== manifest.integrity) {
            throw new Error('Пакет Matrix не соответствует закреплённому SHA-512');
        }
        execFileSync('npm', [
            'install', '--prefix', temporary,
            '--no-save', '--ignore-scripts', '--no-package-lock',
            '--no-audit', '--no-fund',
            '--registry=https://registry.npmjs.org/',
            tarball,
        ], { stdio: 'inherit', timeout: 120000 });

        const source = join(temporary, 'node_modules', '@matrix-org', 'matrix-sdk-crypto-wasm');
        const metadata = JSON.parse(readFileSync(join(source, 'package.json'), 'utf8'));
        if (metadata.name !== packageName || metadata.version !== pinnedVersion) {
            throw new Error('Установленный криптодвижок не соответствует закреплённой версии');
        }

        verifyFiles(source);
        // В дистрибутив копируются только закреплённые браузерные файлы и лицензия.
        mkdirSync(join(destination, 'pkg'), { recursive: true });
        for (const file of Object.keys(files)) {
            cpSync(join(source, file), join(destination, file));
        }
        writeFileSync(join(destination, 'MANIFEST.json'), JSON.stringify(manifest, null, 2) + '\n');
        verifyBundle(destination);
        process.stdout.write('Криптодвижок Matrix ' + pinnedVersion + ' установлен локально.\n');
    } else {
        throw new Error('Использование: node tools/install-messenger-e2ee-sdk.mjs [--verify КАТАЛОГ]');
    }
} catch (error) {
    process.stderr.write('Не удалось установить криптодвижок: ' + error.message + '\n');
    process.exitCode = 1;
} finally {
    if (temporary) rmSync(temporary, { recursive: true, force: true });
}
