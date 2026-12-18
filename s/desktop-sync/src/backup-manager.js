const crypto = require('node:crypto');
const fs = require('node:fs');
const fsp = require('node:fs/promises');
const path = require('node:path');
const { PassThrough, Transform } = require('node:stream');
const { pipeline } = require('node:stream/promises');
const { randomUUID } = require('node:crypto');
const { validPath } = require('./transfer-plan');

const HASH_PATTERN = /^[a-f0-9]{64}$/;
const OPERATION_ID_PATTERN = /^[a-f0-9]{20}$/;

function sideKey(side, relativePath) { return side + ':' + relativePath; }

function buildBackupPlan(transferPlan, approval, now = Date.now()) {
  if (!transferPlan || transferPlan.mode !== 'dry-run' || transferPlan.executionEnabled !== false ||
      !HASH_PATTERN.test(transferPlan.fingerprint || '') || !Array.isArray(transferPlan.operations) ||
      !approval || approval.executionEnabled !== false ||
      approval.planFingerprint !== transferPlan.fingerprint ||
      !Number.isFinite(approval.expiresAt) || approval.expiresAt <= now ||
      !Array.isArray(approval.operationIds) || approval.operationIds.length < 1 ||
      approval.operationIds.length > 500) {
    throw new Error('برای تهیه Backup، تأیید معتبر و منطبق با طرح فعلی لازم است.');
  }
  if (approval.operationIds.some(id => typeof id !== 'string' || !OPERATION_ID_PATTERN.test(id)) ||
      new Set(approval.operationIds).size !== approval.operationIds.length) {
    throw new Error('فهرست عملیات تأییدشده معتبر نیست.');
  }

  const items = [];
  const uniqueTargets = new Set();
  for (const id of approval.operationIds) {
    const operation = transferPlan.operations.find(item => item.id === id);
    if (!operation || operation.destructive !== true || operation.requiresSeparateApproval !== true) {
      throw new Error('یکی از عملیات تأییدشده دیگر در طرح فعلی وجود ندارد یا مخرب نیست.');
    }
    const remote = operation.action === 'upload' || operation.action === 'delete-remote' || operation.action === 'rename-remote';
    const local = operation.action === 'download' || operation.action === 'delete-local' || operation.action === 'rename-local';
    if (!remote && !local) throw new Error('نوع عملیات برای تهیه Backup پشتیبانی نمی‌شود.');
    const backupPath = operation.action.startsWith('rename-') ? operation.fromPath : operation.targetPath;
    if (!validPath(backupPath) || !HASH_PATTERN.test(operation.expectedTargetHash || '')) {
      throw new Error('مسیر یا hash مقصد برای تهیه Backup معتبر نیست؛ عملیات متوقف شد.');
    }
    const targetKey = sideKey(remote ? 'remote' : 'local', backupPath);
    if (uniqueTargets.has(targetKey)) throw new Error('یک فایل مقصد در طرح چند بار برای Backup انتخاب شده است؛ طرح باید بازبینی شود.');
    uniqueTargets.add(targetKey);
    items.push({
      operationId: id,
      side: remote ? 'remote' : 'local',
      originalPath: backupPath,
      expectedHash: operation.expectedTargetHash,
      expectedSize: Number.isSafeInteger(operation.expectedTargetSize) && operation.expectedTargetSize >= 0 ? operation.expectedTargetSize : null,
      action: operation.action, resultingPath: operation.action === 'rename-remote' || operation.action === 'rename-local' ? null : operation.targetPath,
      expectedAfterExists: !['delete-remote','delete-local'].includes(operation.action), expectedAfterHash: ['upload','download'].includes(operation.action) ? operation.sourceHash : null
    });
  }
  items.sort((a,b) => a.side.localeCompare(b.side) || a.originalPath.localeCompare(b.originalPath));
  const fingerprint = crypto.createHash('sha256').update(JSON.stringify({
    transferFingerprint: transferPlan.fingerprint, items
  })).digest('hex');
  return {
    schemaVersion: 1,
    mode: 'backup-only',
    executionEnabled: false,
    transferFingerprint: transferPlan.fingerprint,
    fingerprint,
    items
  };
}

function isInside(root, target) {
  const relative = path.relative(root, target);
  return relative !== '' && !relative.startsWith('..' + path.sep) && relative !== '..' && !path.isAbsolute(relative);
}

async function ensureDirectory(root, directory) {
  await fsp.mkdir(directory, { recursive: true, mode: 0o700 });
  const realRoot = await fsp.realpath(root);
  const realDirectory = await fsp.realpath(directory);
  if (realDirectory !== realRoot && !isInside(realRoot, realDirectory)) {
    throw new Error('مسیر ذخیره Backup از پوشه امن خارج شده است.');
  }
}

async function writeManifestAtomic(file, value) {
  const temporary = file + '.tmp-' + randomUUID();
  try {
    await fsp.writeFile(temporary, JSON.stringify(value, null, 2), { flag: 'wx', mode: 0o600 });
    await fsp.rename(temporary, file);
  } catch (error) {
    await fsp.rm(temporary, { force: true }).catch(() => {});
    throw error;
  }
}

async function verifyStoredBackup(file, expectedHash, expectedSize) {
  const hash = crypto.createHash('sha256');
  let bytes = 0;
  for await (const chunk of fs.createReadStream(file)) {
    hash.update(chunk);
    bytes += chunk.length;
  }
  if (hash.digest('hex') !== expectedHash || bytes !== expectedSize) {
    throw new Error('راستی‌آزمایی فایل ذخیره‌شده Backup ناموفق بود.');
  }
}

async function backupLocalFile(localRoot, relativePath, destination, expectedHash) {
  const root = await fsp.realpath(localRoot);
  const source = path.resolve(root, ...relativePath.split('/'));
  if (!isInside(root, source)) throw new Error('مسیر فایل محلی خارج از ریشه سایت است.');
  const before = await fsp.lstat(source);
  if (!before.isFile() || before.isSymbolicLink()) throw new Error('فایل مقصد محلی وجود ندارد یا فایل عادی نیست.');
  const realSource = await fsp.realpath(source);
  if (!isInside(root, realSource)) throw new Error('مسیر واقعی فایل محلی از ریشه سایت خارج است.');
  const sourceStat = await fsp.stat(realSource);
  const temporary = destination + '.partial-' + randomUUID();
  const hash = crypto.createHash('sha256');
  let bytes = 0;
  const meter = new Transform({
    transform(chunk, encoding, callback) {
      hash.update(chunk); bytes += chunk.length; callback(null, chunk);
    }
  });
  try {
    await pipeline(fs.createReadStream(realSource), meter,
      fs.createWriteStream(temporary, { flags: 'wx', mode: 0o600 }));
    const after = await fsp.stat(realSource);
    const digest = hash.digest('hex');
    if (digest !== expectedHash || bytes !== sourceStat.size ||
        after.size !== sourceStat.size || after.mtimeMs !== sourceStat.mtimeMs ||
        after.ino !== sourceStat.ino) {
      throw new Error('فایل محلی هنگام تهیه Backup تغییر کرده یا hash آن با طرح انتقال منطبق نیست.');
    }
    await fsp.rename(temporary, destination);
    try { await verifyStoredBackup(destination, digest, bytes); }
    catch (error) { await fsp.rm(destination, { force: true }).catch(() => {}); throw error; }
    return { sha256: digest, size: bytes };
  } catch (error) {
    await fsp.rm(temporary, { force: true }).catch(() => {});
    throw error;
  }
}

async function backupRemoteFile(readRemoteFile, remotePath, destination, expectedHash) {
  const temporary = destination + '.partial-' + randomUUID();
  const pass = new PassThrough();
  const hash = crypto.createHash('sha256');
  let bytes = 0;
  const meter = new Transform({
    transform(chunk, encoding, callback) {
      hash.update(chunk); bytes += chunk.length; callback(null, chunk);
    }
  });
  const writing = pipeline(pass, meter,
    fs.createWriteStream(temporary, { flags: 'wx', mode: 0o600 }));
  writing.catch(() => {});
  try {
    await readRemoteFile(remotePath, pass);
    if (!pass.writableEnded) pass.end();
    await writing;
    const digest = hash.digest('hex');
    if (digest !== expectedHash) throw new Error('hash فایل ریموت با طرح انتقال منطبق نیست؛ Backup رد شد.');
    await fsp.rename(temporary, destination);
    try { await verifyStoredBackup(destination, digest, bytes); }
    catch (error) { await fsp.rm(destination, { force: true }).catch(() => {}); throw error; }
    return { sha256: digest, size: bytes };
  } catch (error) {
    pass.destroy();
    await writing.catch(() => {});
    await fsp.rm(temporary, { force: true }).catch(() => {});
    throw error;
  }
}

async function createBackupSession({ backupRoot, profileId, transferPlan, approval, localRoot, readRemoteFile }) {
  if (typeof profileId !== 'string' || !profileId || profileId.length > 64) throw new Error('شناسه سایت معتبر نیست.');
  if (typeof localRoot !== 'string' || !path.isAbsolute(localRoot)) throw new Error('ریشه محلی سایت معتبر نیست.');
  const plan = buildBackupPlan(transferPlan, approval);
  if (plan.items.some(item => item.side === 'remote') && typeof readRemoteFile !== 'function') {
    throw new Error('روش امن خواندن فایل ریموت در دسترس نیست.');
  }
  const profileKey = crypto.createHash('sha256').update(profileId).digest('hex');
  await fsp.mkdir(backupRoot, { recursive: true, mode: 0o700 });
  const profileDirectory = path.join(backupRoot, profileKey);
  await ensureDirectory(backupRoot, profileDirectory);
  const sessionId = randomUUID();
  const sessionDirectory = path.join(profileDirectory, sessionId);
  await fsp.mkdir(sessionDirectory, { mode: 0o700 });
  const manifestPath = path.join(sessionDirectory, 'manifest.json');
  const manifest = {
    schemaVersion: 1, sessionId, transferFingerprint: plan.transferFingerprint,
    backupFingerprint: plan.fingerprint, status: 'in-progress',
    createdAt: new Date().toISOString(), completedAt: null, items: []
  };
  await writeManifestAtomic(manifestPath, manifest);
  try {
    for (const item of plan.items) {
      const destination = path.join(sessionDirectory, 'files', item.side, ...item.originalPath.split('/'));
      await ensureDirectory(sessionDirectory, path.dirname(destination));
      const result = item.side === 'local'
        ? await backupLocalFile(localRoot, item.originalPath, destination, item.expectedHash)
        : await backupRemoteFile(readRemoteFile, item.originalPath, destination, item.expectedHash);
      if (item.expectedSize !== null && result.size !== item.expectedSize) {
        await fsp.rm(destination, { force: true });
        throw new Error('اندازه Backup با اندازه ثبت‌شده در طرح انتقال یکسان نیست.');
      }
      manifest.items.push({
        operationId: item.operationId, side: item.side, originalPath: item.originalPath,
        storedPath: path.relative(sessionDirectory, destination).split(path.sep).join('/'),
        action: item.action, resultingPath: item.resultingPath,
        expectedAfterExists: item.expectedAfterExists, expectedAfterHash: item.expectedAfterHash,
        sha256: result.sha256, size: result.size, completedAt: new Date().toISOString()
      });
      await writeManifestAtomic(manifestPath, manifest);
    }
    manifest.status = 'complete';
    manifest.completedAt = new Date().toISOString();
    await writeManifestAtomic(manifestPath, manifest);
    return {
      sessionId, status: manifest.status, itemCount: manifest.items.length,
      manifestPath: path.relative(backupRoot, manifestPath).split(path.sep).join('/'),
      backupFingerprint: plan.fingerprint, transferFingerprint: plan.transferFingerprint,
      executionEnabled: false
    };
  } catch (error) {
    manifest.status = 'failed';
    manifest.error = 'تهیه همه نسخه‌های پشتیبان کامل نشد؛ هیچ عملیات انتقالی اجرا نشده است.';
    manifest.failedAt = new Date().toISOString();
    await writeManifestAtomic(manifestPath, manifest).catch(() => {});
    throw new Error(manifest.error + ' شناسه نشست Backup: ' + sessionId);
  }
}


async function verifyBackupSession({ backupRoot, profileId, sessionId, transferFingerprint, operationIds }) {
  if (typeof profileId !== 'string' || typeof sessionId !== 'string' ||
      !/^[0-9a-f-]{36}$/i.test(sessionId) || !HASH_PATTERN.test(transferFingerprint || '') ||
      !Array.isArray(operationIds)) throw new Error('مشخصات نشست Backup معتبر نیست.');
  const profileKey = crypto.createHash('sha256').update(profileId).digest('hex');
  const profileDirectory = path.join(backupRoot, profileKey);
  const sessionDirectory = path.join(profileDirectory, sessionId);
  const realRoot = await fsp.realpath(backupRoot);
  const realSession = await fsp.realpath(sessionDirectory);
  if (!isInside(realRoot, realSession)) throw new Error('مسیر نشست Backup خارج از مخزن مجاز است.');
  const manifest = JSON.parse(await fsp.readFile(path.join(realSession, 'manifest.json'), 'utf8'));
  if (manifest.status !== 'complete' || manifest.sessionId !== sessionId ||
      manifest.transferFingerprint !== transferFingerprint ||
      !Array.isArray(manifest.items) ||
      JSON.stringify([...manifest.items.map(item => item.operationId)].sort()) !== JSON.stringify([...operationIds].sort())) {
    throw new Error('نسخه پشتیبان کامل و منطبق با عملیات تأییدشده موجود نیست.');
  }
  for (const item of manifest.items) {
    if (!validPath(item.storedPath) || !HASH_PATTERN.test(item.sha256 || '') ||
        !Number.isSafeInteger(item.size) || item.size < 0) throw new Error('اطلاعات یکی از فایل‌های Backup معتبر نیست.');
    const stored = path.resolve(realSession, ...item.storedPath.split('/'));
    if (!isInside(realSession, stored)) throw new Error('مسیر فایل Backup خارج از نشست است.');
    const stat = await fsp.lstat(stored);
    if (!stat.isFile() || stat.isSymbolicLink()) throw new Error('فایل Backup وجود ندارد یا فایل عادی نیست.');
    const realStored = await fsp.realpath(stored);
    if (!isInside(realSession, realStored)) throw new Error('مسیر واقعی فایل Backup از پوشه نشست خارج شده است.');
    await verifyStoredBackup(realStored, item.sha256, item.size);
  }
  return { manifest, sessionDirectory: realSession };
}

module.exports = { buildBackupPlan, createBackupSession, verifyBackupSession };
