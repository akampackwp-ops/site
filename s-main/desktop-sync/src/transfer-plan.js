const crypto = require('node:crypto');

function validPath(value) {
  return typeof value === 'string' && value.length > 0 && !value.startsWith('/') && !/^[a-zA-Z]:/.test(value) &&
    !value.includes(String.fromCharCode(92)) && !value.includes(String.fromCharCode(0)) &&
    value.split('/').every(part => part && part !== '.' && part !== '..');
}

function entryHash(entry) {
  return entry && entry.disposition === 'managed' && /^[a-f0-9]{64}$/.test(entry.sha256 || '')
    ? entry.sha256 : null;
}

function buildTransferPlan(compareResult) {
  if (!compareResult || compareResult.status !== 'compared' || !Array.isArray(compareResult.changes)) {
    throw new Error('برای ساخت Transfer Plan به نتیجه مقایسه معتبر با baseline نیاز است.');
  }

  const operations = [];
  const skipped = [];
  const byPath = new Map(compareResult.changes.filter(item => item && typeof item.path === 'string').map(item => [item.path, item]));
  const add = (item, spec) => {
    const sourceHash = spec.sourceHash || null;
    const targetHash = spec.targetHash || null;
    if (!validPath(spec.sourcePath) || (spec.targetPath && !validPath(spec.targetPath)) ||
        (spec.fromPath && !validPath(spec.fromPath)) || (spec.toPath && !validPath(spec.toPath))) {
      skipped.push({ path:item.path, status:item.status, reason:'مسیر مبدا یا مقصد معتبر و نسبی نیست.' });
      return;
    }
    if (spec.targetPresent && (!targetHash || !/^[a-f0-9]{64}$/.test(targetHash))) {
      skipped.push({ path:item.path, status:item.status, reason:'محتوای فعلی مقصد hash معتبر ندارد؛ برای جلوگیری از overwrite یا حذف نامطمئن، عملیات رد شد.' });
      return;
    }
    if (!sourceHash || !/^[a-f0-9]{64}$/.test(sourceHash)) {
      skipped.push({ path:item.path, status:item.status, reason:'hash معتبر فایل منبع موجود نیست؛ عملیات قابل برنامه‌ریزی نیست.' });
      return;
    }
    const destructive = ['delete-local','delete-remote','rename-local','rename-remote'].includes(spec.action) ||
      (spec.action === 'upload' && targetHash !== null) || (spec.action === 'download' && targetHash !== null);
    const operation = {
      direction: spec.direction, action: spec.action,
      sourcePath: spec.sourcePath, targetPath: spec.targetPath || null,
      fromPath: spec.fromPath || null, toPath: spec.toPath || null,
      sourceHash, expectedTargetHash: targetHash,
      size: Number.isSafeInteger(spec.size) && spec.size >= 0 ? spec.size : null,
      expectedTargetSize: Number.isSafeInteger(spec.targetSize) && spec.targetSize >= 0 ? spec.targetSize : null,
      destructive, requiresSeparateApproval: destructive,
      changePath: item.path
    };
    operation.id = crypto.createHash('sha256').update(JSON.stringify(operation)).digest('hex').slice(0, 20);
    operations.push(operation);
  };

  for (const item of compareResult.changes) {
    if (!item || typeof item !== 'object') continue;
    const status = item.status;
    if (['unchanged','sameChange'].includes(status) || status === 'protected' || status === 'uncomparable' ||
        status === 'conflict' || status === 'renameConflict' || status === 'baseline-missing') {
      skipped.push({ path:item.path || null, status:status || 'unknown', reason:
        status === 'protected' ? 'مسیر محافظت‌شده است.' :
        status === 'uncomparable' ? 'محتوای فایل قابل راستی‌آزمایی نیست.' :
        status === 'conflict' || status === 'renameConflict' ? 'تعارض باید ابتدا به‌صورت دستی حل شود.' :
        'تغییری برای انتقال وجود ندارد.' });
      continue;
    }

    if (status === 'localOnly' && ['addLocal','modifyLocal'].includes(item.changeType)) {
      add(item,{direction:'push',action:'upload',sourcePath:item.path,targetPath:item.path,
        sourceHash:entryHash(item.local),targetHash:entryHash(item.remote),targetPresent:Boolean(item.remote),size:item.local?.size,targetSize:item.remote?.size});
    } else if (status === 'remoteOnly' && ['addRemote','modifyRemote'].includes(item.changeType)) {
      add(item,{direction:'pull',action:'download',sourcePath:item.path,targetPath:item.path,
        sourceHash:entryHash(item.remote),targetHash:entryHash(item.local),targetPresent:Boolean(item.local),size:item.remote?.size,targetSize:item.local?.size});
    } else if (status === 'localOnly' && item.changeType === 'deleteLocal') {
      add(item,{direction:'push',action:'delete-remote',sourcePath:item.path,targetPath:item.path,
        sourceHash:entryHash(item.baseline),targetHash:entryHash(item.remote),targetPresent:Boolean(item.remote),size:item.baseline?.size,targetSize:item.remote?.size});
    } else if (status === 'remoteOnly' && item.changeType === 'deleteRemote') {
      add(item,{direction:'pull',action:'delete-local',sourcePath:item.path,targetPath:item.path,
        sourceHash:entryHash(item.baseline),targetHash:entryHash(item.local),targetPresent:Boolean(item.local),size:item.baseline?.size,targetSize:item.local?.size});
    } else if (status === 'renameLocal' && item.changeType === 'rename') {
      const target = byPath.get(item.newPathLocal);
      if (target?.remote) {
        skipped.push({path:item.path,status,reason:'مسیر مقصد از قبل در هاست وجود دارد؛ rename در dry-run نیز برنامه‌ریزی نشد.'});
        continue;
      }
      add(item,{direction:'push',action:'rename-remote',sourcePath:item.newPathLocal,targetPath:item.newPathLocal,
        fromPath:item.oldPath,toPath:item.newPathLocal,sourceHash:entryHash(item.local),targetHash:entryHash(item.remote),targetPresent:Boolean(item.remote),size:item.local?.size,targetSize:item.remote?.size});
    } else if (status === 'renameRemote' && item.changeType === 'rename') {
      const target = byPath.get(item.newPathRemote);
      if (target?.local) {
        skipped.push({path:item.path,status,reason:'مسیر مقصد از قبل در لوکال وجود دارد؛ rename در dry-run نیز برنامه‌ریزی نشد.'});
        continue;
      }
      add(item,{direction:'pull',action:'rename-local',sourcePath:item.newPathRemote,targetPath:item.newPathRemote,
        fromPath:item.oldPath,toPath:item.newPathRemote,sourceHash:entryHash(item.remote),targetHash:entryHash(item.local),targetPresent:Boolean(item.local),size:item.remote?.size,targetSize:item.local?.size});
    } else {
      skipped.push({path:item.path || null,status:status || 'unknown',reason:'این نوع تغییر در این نسخه به عملیات امن و مشخصی قابل تبدیل نیست.'});
    }
  }

  operations.sort((a,b)=>a.direction.localeCompare(b.direction)||a.action.localeCompare(b.action)||a.sourcePath.localeCompare(b.sourcePath));
  const summary = {
    totalChanges: compareResult.changes.length,
    planned: operations.length,
    push: operations.filter(item=>item.direction==='push').length,
    pull: operations.filter(item=>item.direction==='pull').length,
    destructive: operations.filter(item=>item.destructive).length,
    requiresSeparateApproval: operations.filter(item=>item.requiresSeparateApproval).length,
    skipped: skipped.length
  };
  const fingerprint = crypto.createHash('sha256').update(JSON.stringify({
    baselineFingerprint:compareResult.baselineFingerprint||null, operations, skipped
  })).digest('hex');
  return {
    schemaVersion:1, mode:'dry-run', createdAt:new Date().toISOString(),
    comparedAt:compareResult.comparedAt, baselineFingerprint:compareResult.baselineFingerprint||null,
    fingerprint, summary, operations, skipped,
    executionEnabled:false
  };
}

module.exports = { buildTransferPlan, validPath };
