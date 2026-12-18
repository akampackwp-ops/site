const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const { pipeline } = require('node:stream/promises');
const { validPath } = require('./transfer-plan');

const HASH = /^[a-f0-9]{64}$/;
const MAX_BATCH = 25;
const MAX_RETRIES = 1;

async function hashLocalFile(root, relativePath) {
  if (!validPath(relativePath)) throw new Error('مسیر فایل محلی برای Push معتبر نیست.');
  const realRoot = await fs.promises.realpath(root);
  const target = path.resolve(realRoot, ...relativePath.split('/'));
  const relative = path.relative(realRoot, target);
  if (!relative || relative.startsWith('..' + path.sep) || path.isAbsolute(relative)) {
    throw new Error('مسیر فایل منبع از ریشه سایت خارج است.');
  }
  const before = await fs.promises.lstat(target);
  if (!before.isFile() || before.isSymbolicLink()) throw new Error('فایل منبع باید فایل عادی باشد؛ symlink مجاز نیست.');
  const realTarget = await fs.promises.realpath(target);
  const actualRelative = path.relative(realRoot, realTarget);
  if (!actualRelative || actualRelative.startsWith('..' + path.sep) || path.isAbsolute(actualRelative)) {
    throw new Error('مسیر واقعی فایل منبع از ریشه سایت خارج است.');
  }
  const hash = crypto.createHash('sha256');
  let size = 0;
  for await (const chunk of fs.createReadStream(realTarget)) { hash.update(chunk); size += chunk.length; }
  const after = await fs.promises.stat(realTarget);
  if (before.size !== after.size || before.mtimeMs !== after.mtimeMs || before.ino !== after.ino || size !== after.size) {
    throw new Error('فایل منبع حین بررسی تغییر کرده است.');
  }
  return { path: realTarget, sha256: hash.digest('hex'), size, mtimeMs: after.mtimeMs, ino: after.ino };
}

function isRetryable(error) {
  return Boolean(error && (error.retryable === true || ['ETIMEDOUT','ECONNRESET','EPIPE','ECONNABORTED','ENETUNREACH','EAI_AGAIN'].includes(error.code)));
}

async function executePushBatch({ operations, localRoot, remoteRoot, adapter, backupSession, approvedOperationIds = [], onProgress = () => {} }) {
  if (!Array.isArray(operations) || operations.length < 1 || operations.length > MAX_BATCH ||
      !adapter || !['exists','hash','upload','remove','rename'].every(key => typeof adapter[key] === 'function')) {
    throw new Error('بسته Push یا اتصال امن مقصد معتبر نیست؛ حداکثر ۲۵ عملیات در هر بسته مجاز است.');
  }
  if (typeof remoteRoot !== 'string' || !remoteRoot.startsWith('/') || remoteRoot.includes('\\') || remoteRoot.includes('\0') || path.posix.normalize(remoteRoot) !== remoteRoot || remoteRoot.split('/').includes('..')) {
    throw new Error('ریشه مقصد ریموت معتبر نیست.');
  }
  const approved = new Set(approvedOperationIds);
  const backupItems = new Set((backupSession?.items || []).map(item => item.operationId));
  if (operations.some(op => op.destructive && (!approved.has(op.id) || !backupItems.has(op.id)))) {
    throw new Error('هر عملیات مخرب Push باید جداگانه تأیید و Backup کامل آن ثبت شده باشد.');
  }

  const results = [];
  for (const operation of operations) {
    if (!operation || operation.direction !== 'push' || !['upload','delete-remote','rename-remote'].includes(operation.action) ||
        typeof operation.id !== 'string' || !/^[a-f0-9]{20}$/.test(operation.id) ||
        !validPath(operation.targetPath) || (operation.action === 'rename-remote' &&
          (!validPath(operation.fromPath) || !validPath(operation.toPath)))) {
      throw new Error('یکی از عملیات Push دارای مسیر یا نوع نامعتبر است؛ بسته اجرا نشد.');
    }
    if (operation.destructive && (!HASH.test(operation.expectedTargetHash || '') || operation.requiresSeparateApproval !== true)) {
      throw new Error('عملیات مخرب بدون hash مقصد معتبر قابل اجرا نیست.');
    }
    let source = null;
    const remotePath = relative => path.posix.join(remoteRoot, ...relative.split('/'));
    const targetPath = remotePath(operation.action === 'rename-remote' ? operation.toPath : operation.targetPath);
    const oldPath = operation.action === 'rename-remote' ? remotePath(operation.fromPath) : null;

    let completed = false;
    let lastError;
    for (let attempt = 0; attempt <= MAX_RETRIES && !completed; attempt++) {
      try {
        if (operation.action === 'upload' || operation.action === 'rename-remote') {
          source = await hashLocalFile(localRoot, operation.sourcePath);
          if (source.sha256 !== operation.sourceHash ||
              (Number.isSafeInteger(operation.size) && source.size !== operation.size)) {
            throw new Error('فایل محلی با منبع ثبت‌شده در طرح انتقال یکسان نیست؛ اسکن و Dry-run را تکرار کن.');
          }
        }
        if (operation.action === 'upload') {
          const exists = await adapter.exists(targetPath);
          if (operation.expectedTargetHash) {
            if (!exists) throw new Error('فایل مقصد overwrite دیگر وجود ندارد؛ اجرای Push متوقف شد.');
            const current = await adapter.hash(targetPath);
            if (current.sha256 === operation.sourceHash && current.size === source.size) {
              results.push({ id:operation.id, status:'already-applied', action:operation.action, path:operation.targetPath });
              completed = true;
              break;
            }
            if (current.sha256 !== operation.expectedTargetHash) throw new Error('فایل مقصد پس از Backup تغییر کرده است؛ Push برای جلوگیری از حذف تغییر جدید متوقف شد.');
          } else if (exists) {
            const current = await adapter.hash(targetPath);
            if (current.sha256 === operation.sourceHash) {
              results.push({ id:operation.id, status:'already-applied', action:operation.action, path:operation.targetPath });
              completed = true;
              break;
            }
            throw new Error('مسیر مقصد از زمان Dry-run ایجاد شده است؛ overwrite خودکار مجاز نیست.');
          }
          await adapter.upload(source.path, targetPath, operation.id + '-' + attempt, { expectedTargetHash:operation.expectedTargetHash, expectedSourceHash:source.sha256, expectedSourceSize:source.size });
          const uploaded = await adapter.hash(targetPath);
          if (uploaded.sha256 !== source.sha256 || uploaded.size !== source.size) {
            throw new Error('راستی‌آزمایی فایل Push پس از آپلود ناموفق بود.');
          }
        } else if (operation.action === 'delete-remote') {
          const exists = await adapter.exists(targetPath);
          if (!exists) {
            results.push({ id:operation.id, status:'already-applied', action:operation.action, path:operation.targetPath });
            completed = true;
            break;
          }
          const current = await adapter.hash(targetPath);
          if (current.sha256 !== operation.expectedTargetHash) throw new Error('فایل مقصد پیش از حذف تغییر کرده است؛ حذف متوقف شد.');
          await adapter.remove(targetPath, operation.expectedTargetHash);
          if (await adapter.exists(targetPath)) throw new Error('پس از حذف، فایل مقصد هنوز وجود دارد.');
        } else {
          if (source.sha256 !== operation.sourceHash ||
              (Number.isSafeInteger(operation.size) && source.size !== operation.size)) {
            throw new Error('فایل جدید محلی برای rename با طرح انتقال منطبق نیست.');
          }
          const fromExists = await adapter.exists(oldPath);
          const toExists = await adapter.exists(targetPath);
          if (!fromExists && toExists) {
            const moved = await adapter.hash(targetPath);
            if (moved.sha256 === operation.sourceHash) {
              results.push({ id:operation.id, status:'already-applied', action:operation.action, path:operation.toPath });
              completed = true;
              break;
            }
          }
          if (!fromExists) throw new Error('فایل مبدأ rename در هاست وجود ندارد.');
          if (toExists) throw new Error('مسیر جدید rename از قبل در هاست وجود دارد.');
          const current = await adapter.hash(oldPath);
          if (current.sha256 !== operation.expectedTargetHash) throw new Error('فایل مبدأ rename پس از Backup تغییر کرده است؛ عملیات متوقف شد.');
          await adapter.rename(oldPath, targetPath, operation.expectedTargetHash);
          if (!(await adapter.exists(targetPath))) throw new Error('فایل در مسیر جدید پس از rename پیدا نشد.');
          const moved = await adapter.hash(targetPath);
          if (moved.sha256 !== operation.sourceHash) throw new Error('راستی‌آزمایی hash فایل پس از rename ناموفق بود.');
        }
        results.push({ id:operation.id, status:'complete', action:operation.action, path:operation.targetPath });
        completed = true;
      } catch (error) {
        lastError = error;
        if (attempt >= MAX_RETRIES || !isRetryable(error)) break;
      }
    }
    if (!completed) {
      results.push({ id:operation.id, status:'failed', action:operation.action, path:operation.targetPath,
        error:'عملیات کامل نشد؛ وضعیت مقصد را دوباره اسکن کن.' });
      onProgress({ completed:results.length, total:operations.length, operationId:operation.id, status:'failed' });
      throw Object.assign(new Error('اجرای Push در یک عملیات متوقف شد؛ عملیات بعدی اجرا نشد. ' + (lastError?.message || 'خطای نامشخص')), {
        results, failedOperationId:operation.id
      });
    }
    onProgress({ completed:results.length, total:operations.length, operationId:operation.id, status:results.at(-1).status });
  }
  return { status:'complete', executionEnabled:true, total:operations.length, results };
}

module.exports = { executePushBatch, hashLocalFile, MAX_BATCH, MAX_RETRIES };
