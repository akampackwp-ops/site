const crypto = require('node:crypto');

function indexManifest(manifest, label) {
  if (!manifest || manifest.schemaVersion !== 1 || !Array.isArray(manifest.entries)) {
    throw new Error('Manifest ' + label + ' معتبر یا پشتیبانی‌شده نیست.');
  }
  const map = new Map();
  for (const entry of manifest.entries) {
    if (!entry || typeof entry.path !== 'string' || !entry.path || entry.path.startsWith('/') || entry.path.includes(String.fromCharCode(92)) || entry.path.includes(String.fromCharCode(0)) ||
        entry.path.split('/').some(part => !part || part === '.' || part === '..') ||
        entry.type !== 'file' || !['managed', 'protected'].includes(entry.disposition)) {
      throw new Error('ساختار ورودی در manifest ' + label + ' معتبر نیست.');
    }
    if (map.has(entry.path)) throw new Error('مسیر تکراری در manifest ' + label + ': ' + entry.path);
    if (entry.disposition === 'managed' && entry.sha256 !== null && entry.sha256 !== undefined &&
        !/^[a-f0-9]{64}$/.test(entry.sha256)) {
      throw new Error('هش فایل مدیریت‌شده در manifest ' + label + ' معتبر نیست.');
    }
    map.set(entry.path, entry);
  }
  return map;
}

function fingerprintEntry(entry) {
  if (!entry) return null;
  if (entry.disposition !== 'managed' || !/^[a-f0-9]{64}$/.test(entry.sha256 || '')) return null;
  return 'managed:' + entry.sha256;
}

function createSharedBaseline(localManifest, remoteManifest) {
  const local = indexManifest(localManifest, 'local');
  const remote = indexManifest(remoteManifest, 'remote');
  const paths = [...new Set([...local.keys(), ...remote.keys()])].sort();
  const entries = [];
  for (const filePath of paths) {
    const l = local.get(filePath);
    const r = remote.get(filePath);
    if ((l && l.disposition === 'protected') || (r && r.disposition === 'protected')) {
      entries.push({ path:filePath, type:'file', disposition:'protected', size:l?.size ?? r?.size ?? null, mtimeMs:l?.mtimeMs ?? r?.mtimeMs ?? null, sha256:null });
      continue;
    }
    if (!l || !r) throw new Error('برای ثبت baseline مشترک، فایل‌های دو سمت باید کاملاً یکسان باشند: ' + filePath);
    if (fingerprintEntry(l) === null || fingerprintEntry(r) === null || fingerprintEntry(l) !== fingerprintEntry(r)) {
      throw new Error('برای ثبت baseline مشترک، محتوای دو سمت باید یکسان باشد: ' + filePath);
    }
    entries.push({
      path: filePath, type: 'file', disposition: 'managed',
      size: l.size ?? null, mtimeMs: l.mtimeMs ?? null, sha256: l.sha256
    });
  }
  return {
    schemaVersion: 1, createdAt: new Date().toISOString(),
    localCreatedAt: localManifest.createdAt, remoteCreatedAt: remoteManifest.createdAt,
    entries, fingerprint: crypto.createHash('sha256').update(JSON.stringify(entries)).digest('hex')
  };
}

function detectRenames(baseline, local, remote) {
  const removedLocal = [], removedRemote = [], addedLocal = [], addedRemote = [];
  const baselineHashCounts = new Map();
  for (const entry of baseline.values()) {
    const hash = fingerprintEntry(entry);
    if (hash) baselineHashCounts.set(hash, (baselineHashCounts.get(hash) || 0) + 1);
  }
  for (const [filePath, baseEntry] of baseline) {
    const hash = fingerprintEntry(baseEntry);
    if (!hash) continue;
    if (!local.has(filePath)) removedLocal.push({ path:filePath, hash });
    if (!remote.has(filePath)) removedRemote.push({ path:filePath, hash });
  }
  for (const [filePath, entry] of local) if (!baseline.has(filePath) && fingerprintEntry(entry)) addedLocal.push({ path:filePath, hash:fingerprintEntry(entry) });
  for (const [filePath, entry] of remote) if (!baseline.has(filePath) && fingerprintEntry(entry)) addedRemote.push({ path:filePath, hash:fingerprintEntry(entry) });
  const pairUnique = (removed, added) => {
    const byHash = new Map(), removedCounts = new Map();
    for (const item of added) {
      if (!byHash.has(item.hash)) byHash.set(item.hash, []);
      byHash.get(item.hash).push(item);
    }
    for (const item of removed) removedCounts.set(item.hash, (removedCounts.get(item.hash) || 0) + 1);
    const pairs = [];
    for (const oldItem of removed) {
      const matches = byHash.get(oldItem.hash) || [];
      if (matches.length === 1 && removedCounts.get(oldItem.hash) === 1 && baselineHashCounts.get(oldItem.hash) === 1) {
        pairs.push({ oldPath:oldItem.path, newPath:matches[0].path, hash:oldItem.hash });
      }
    }
    return pairs;
  };
  return {
    local: pairUnique(removedLocal, addedLocal),
    remote: pairUnique(removedRemote, addedRemote)
  };
}

function compareThreeWay(baselineManifest, localManifest, remoteManifest) {
  if (!baselineManifest) return {
    schemaVersion:1, status:'baseline-missing', comparedAt:new Date().toISOString(),
    changes:[], counts:{unchanged:0,localOnly:0,remoteOnly:0,sameChange:0,conflict:0,protected:0},
    message:'baseline مشترک ثبت نشده است؛ ابتدا دو سمت را اسکن و baseline را با تأیید کاربر ثبت کنید.'
  };
  const baseline = indexManifest(baselineManifest, 'baseline');
  const local = indexManifest(localManifest, 'local');
  const remote = indexManifest(remoteManifest, 'remote');
  const paths = [...new Set([...baseline.keys(), ...local.keys(), ...remote.keys()])].sort();
  const changes = [];
  const counts = {
    unchanged:0, localOnly:0, remoteOnly:0, sameChange:0, conflict:0, protected:0,
    addLocal:0, addRemote:0, addBothSame:0, addBothDifferent:0,
    modifyLocal:0, modifyRemote:0, modifyBothSame:0, modifyBothDifferent:0, deleteLocal:0, deleteRemote:0, deleteBoth:0,
    renameLocal:0, renameRemote:0, renameBothSame:0, renameConflict:0, uncomparable:0
  };
  const renamed = detectRenames(baseline, local, remote);
  const consumed = new Set();
  const remoteByOld = new Map(renamed.remote.map(item=>[item.oldPath,item]));
  const localByOld = new Map(renamed.local.map(item=>[item.oldPath,item]));
  for (const oldPath of new Set([...localByOld.keys(), ...remoteByOld.keys()])) {
    const l=localByOld.get(oldPath), r=remoteByOld.get(oldPath);
    if (l) { consumed.add(l.oldPath); consumed.add(l.newPath); }
    if (r) { consumed.add(r.oldPath); consumed.add(r.newPath); }
    let status;
    if (l && r) status = l.newPath === r.newPath ? 'renameBothSame' : 'renameConflict';
    else status = l ? 'renameLocal' : 'renameRemote';
    counts[status]++;
    if (status === 'renameConflict') counts.conflict++;
    changes.push({ path:oldPath, oldPath, newPathLocal:l?.newPath||null, newPathRemote:r?.newPath||null, status, changeType:'rename', baseline:baseline.get(oldPath)||null, local:l?local.get(l.newPath)||null:local.get(oldPath)||null, remote:r?remote.get(r.newPath)||null:remote.get(oldPath)||null });
  }

  for (const filePath of paths) {
    if (consumed.has(filePath)) continue;
    const b=baseline.get(filePath), l=local.get(filePath), r=remote.get(filePath);
    if ((b && b.disposition==='protected') || (l && l.disposition==='protected') || (r && r.disposition==='protected')) {
      counts.protected++; changes.push({path:filePath,status:'protected',changeType:'uncomparable',baseline:b||null,local:l||null,remote:r||null}); continue;
    }
    const bh=fingerprintEntry(b), lh=fingerprintEntry(l), rh=fingerprintEntry(r);
    if ((b && bh===null) || (l && lh===null) || (r && rh===null)) {
      counts.uncomparable++; changes.push({path:filePath,status:'uncomparable',changeType:'uncomparable',baseline:b||null,local:l||null,remote:r||null}); continue;
    }
    let status, changeType;
    if (!b) {
      if (l && r) {
        if (lh===rh) { status='sameChange'; changeType='addBothSame'; }
        else { status='conflict'; changeType='addBothDifferent'; }
      } else if (l) { status='localOnly'; changeType='addLocal'; }
      else if (r) { status='remoteOnly'; changeType='addRemote'; }
      else continue;
    } else if (!l && !r) { status='sameChange'; changeType='deleteBoth'; }
    else if (!l) {
      if (rh===bh) { status='localOnly'; changeType='deleteLocal'; }
      else { status='conflict'; changeType='deleteLocalModifyRemote'; }
    } else if (!r) {
      if (lh===bh) { status='remoteOnly'; changeType='deleteRemote'; }
      else { status='conflict'; changeType='modifyLocalDeleteRemote'; }
    } else if (lh===bh && rh===bh) { status='unchanged'; changeType='unchanged'; }
    else if (lh!==bh && rh===bh) { status='localOnly'; changeType='modifyLocal'; }
    else if (lh===bh && rh!==bh) { status='remoteOnly'; changeType='modifyRemote'; }
    else if (lh===rh) { status='sameChange'; changeType='modifyBothSame'; }
    else { status='conflict'; changeType='modifyBothDifferent'; }
    counts[status]++;
    if (changeType !== status) counts[changeType]=(counts[changeType]||0)+1;
    changes.push({path:filePath,status,changeType,baseline:b||null,local:l||null,remote:r||null});
  }
  return {schemaVersion:1,status:'compared',comparedAt:new Date().toISOString(),baselineFingerprint:baselineManifest.fingerprint||null,changes,counts};
}

module.exports = { createSharedBaseline, compareThreeWay, indexManifest, detectRenames };
