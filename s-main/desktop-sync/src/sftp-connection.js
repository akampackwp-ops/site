const crypto = require('node:crypto');
const fs = require('node:fs');
const { Client } = require('ssh2');
const { pipeline } = require('node:stream/promises');
const { scanRemoteRoot } = require('./remote-scanner');

function fingerprintFromHash(hash) {
  if (typeof hash !== 'string' || !/^[a-f0-9]{64}$/i.test(hash)) {
    throw new Error('اثر انگشت کلید میزبان در قالب معتبر دریافت نشد.');
  }
  return 'SHA256:' + Buffer.from(hash, 'hex').toString('base64').replace(/=+$/u, '');
}

function fingerprintsMatch(actual, expected) {
  if (typeof actual !== 'string' || typeof expected !== 'string') return false;
  const left = Buffer.from(actual, 'utf8');
  const right = Buffer.from(expected, 'utf8');
  return left.length === right.length && crypto.timingSafeEqual(left, right);
}

function createSftpConnector(ClientClass = Client) {
  async function testConnection({ profile, password, timeoutMs = 20000 }) {
    if (!profile || profile.transport !== 'sftp' || !profile.remoteHost || !profile.remoteRoot || !profile.username) {
      return { ok: false, code: 'PROFILE_INCOMPLETE', message: 'اطلاعات اتصال SFTP کامل نیست.' };
    }
    if (typeof password !== 'string' || !password) {
      return { ok: false, code: 'CREDENTIAL_MISSING', message: 'برای این سایت رمز اتصال ذخیره نشده است.' };
    }
    if (!Number.isInteger(timeoutMs) || timeoutMs < 1000 || timeoutMs > 60000) {
      throw new Error('محدودیت زمانی اتصال معتبر نیست.');
    }

    return new Promise(resolve => {
      const client = new ClientClass();
      let observedFingerprint = null;
      let settled = false;
      let timer;

      const finish = result => {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        try { client.end(); } catch {}
        resolve(result);
      };

      const hostKeyResult = () => {
        if (!observedFingerprint) return null;
        if (!profile.trustedHostFingerprint) {
          return {
            ok: false,
            code: 'HOST_KEY_UNTRUSTED',
            fingerprint: observedFingerprint,
            message: 'کلید میزبان هنوز تأیید نشده است. اثر انگشت را از پنل یا پشتیبانی هاست مستقل بررسی کنید.'
          };
        }
        if (!fingerprintsMatch(observedFingerprint, profile.trustedHostFingerprint)) {
          return {
            ok: false,
            code: 'HOST_KEY_MISMATCH',
            fingerprint: observedFingerprint,
            message: 'کلید میزبان با کلید تأییدشده قبلی متفاوت است؛ اتصال برای جلوگیری از حمله متوقف شد.'
          };
        }
        return null;
      };

      timer = setTimeout(() => finish({
        ok: false, code: 'TIMEOUT', message: 'مهلت اتصال SFTP تمام شد؛ میزبان یا شبکه پاسخ نداد.'
      }), timeoutMs);

      client.on('ready', () => {
        if (settled) return;
        client.sftp((error, sftp) => {
          if (error || !sftp) {
            finish({ ok: false, code: 'SFTP_UNAVAILABLE', message: 'احراز هویت انجام شد اما سرویس SFTP در دسترس نیست.' });
            return;
          }
          sftp.readdir(profile.remoteRoot, (readError, entries) => {
            if (readError) {
              finish({ ok: false, code: 'REMOTE_ROOT_UNAVAILABLE', message: 'اتصال برقرار شد اما مسیر مقصد قابل خواندن نیست؛ مسیر و مجوزهای هاست را بررسی کنید.' });
              return;
            }
            finish({
              ok: true,
              code: 'CONNECTED',
              fingerprint: observedFingerprint,
              remoteEntryCount: Array.isArray(entries) ? entries.length : 0,
              message: 'اتصال SFTP و دسترسی خواندن مسیر مقصد با موفقیت بررسی شد.'
            });
          });
        });
      });

      client.on('error', () => {
        const keyResult = hostKeyResult();
        if (keyResult) finish(keyResult);
        else finish({ ok: false, code: 'CONNECTION_FAILED', message: 'اتصال SFTP برقرار نشد؛ میزبان، پورت، نام کاربری، رمز و دسترسی شبکه را بررسی کنید.' });
      });

      client.on('close', () => {
        if (settled) return;
        const keyResult = hostKeyResult();
        finish(keyResult || { ok: false, code: 'CONNECTION_CLOSED', message: 'اتصال SFTP پیش از تکمیل بررسی بسته شد.' });
      });

      try {
        client.connect({
          host: profile.remoteHost,
          port: profile.port,
          username: profile.username,
          password,
          readyTimeout: timeoutMs,
          keepaliveInterval: 10000,
          keepaliveCountMax: 3,
          hostHash: 'sha256',
          hostVerifier: hash => {
            try {
              observedFingerprint = fingerprintFromHash(hash);
            } catch {
              observedFingerprint = null;
              return false;
            }
            return Boolean(profile.trustedHostFingerprint) &&
              fingerprintsMatch(observedFingerprint, profile.trustedHostFingerprint);
          }
        });
      } catch {
        finish({ ok: false, code: 'CONNECTION_FAILED', message: 'شروع اتصال SFTP ممکن نشد؛ تنظیمات اتصال را بررسی کنید.' });
      }
    });
  }


  async function scanRemote({ profile, password, policy, timeoutMs = 30000 }) {
    if (!profile || profile.transport !== 'sftp' || !profile.trustedHostFingerprint) throw new Error('اتصال SFTP باید با کلید میزبان تأییدشده باشد.');
    if (typeof password !== 'string' || !password) throw new Error('رمز اتصال ذخیره نشده است.');
    return new Promise((resolve, reject) => {
      const client = new ClientClass(); let settled = false, timer;
      const finish = (error, value) => { if (settled) return; settled = true; clearTimeout(timer); try { client.end(); } catch {} if (error) reject(error); else resolve(value); };
      timer = setTimeout(() => finish(new Error('مهلت اسکن ریموت تمام شد.')), timeoutMs);
      client.on('error', () => finish(new Error('اتصال SFTP برای اسکن ریموت ناموفق بود.')));
      client.on('ready', () => client.sftp(async (error, sftp) => {
        if (error || !sftp) return finish(new Error('سرویس SFTP در دسترس نیست.'));
        const call = (method, ...args) => new Promise((res, rej) => sftp[method](...args, (err, value) => err ? rej(err) : res(value)));
        const adapter = {
          list: async dir => (await call('readdir', dir)).map(x => ({ name:x.filename, type:x.attrs.isDirectory()?'directory':x.attrs.isSymbolicLink()?'symlink':x.attrs.isFile()?'file':'other', size:x.attrs.size, mtimeMs:x.attrs.mtime*1000 })),
          readStream: (file, sink) => new Promise((res, rej) => { const stream=sftp.createReadStream(file); stream.on('error',rej); sink.on('error',rej); sink.on('finish',res); stream.pipe(sink); })
        };
        try { finish(null, await scanRemoteRoot(adapter, profile.remoteRoot, policy)); }
        catch { finish(new Error('اسکن ریموت SFTP کامل نشد؛ دسترسی مسیر و پایداری فایل‌ها را بررسی کن.')); }
      }));
      try { client.connect({ host:profile.remoteHost, port:profile.port, username:profile.username, password, readyTimeout:timeoutMs, hostHash:'sha256', hostVerifier:hash=>{ try { return fingerprintsMatch(fingerprintFromHash(hash),profile.trustedHostFingerprint); } catch { return false; } } }); }
      catch { finish(new Error('شروع اتصال SFTP برای اسکن ممکن نشد.')); }
    });
  }


  async function readRemoteFile({ profile, password, remotePath, sink, timeoutMs = 30000 }) {
    if (!profile || profile.transport !== 'sftp' || !profile.trustedHostFingerprint ||
        typeof remotePath !== 'string' || !remotePath.startsWith('/') ||
        remotePath.includes('\\\\') || remotePath.split('/').includes('..') ||
        typeof password !== 'string' || !password || !sink || typeof sink.write !== 'function') {
      throw new Error('درخواست Backup ریموت SFTP معتبر نیست.');
    }
    return new Promise((resolve, reject) => {
      const client = new ClientClass();
      let settled = false;
      let timer;
      const finish = error => {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        try { client.end(); } catch {}
        if (error) reject(new Error('خواندن امن فایل برای Backup از SFTP ناموفق بود.'));
        else resolve();
      };
      timer = setTimeout(() => finish(new Error('timeout')), timeoutMs);
      client.on('error', () => finish(new Error('connection')));
      client.on('ready', () => client.sftp((error, sftp) => {
        if (error || !sftp) return finish(new Error('sftp'));
        const source = sftp.createReadStream(remotePath);
        pipeline(source, sink).then(() => finish()).catch(() => finish(new Error('read')));
      }));
      try {
        client.connect({
          host: profile.remoteHost, port: profile.port, username: profile.username, password,
          readyTimeout: timeoutMs, hostHash: 'sha256',
          hostVerifier: hash => {
            try { return fingerprintsMatch(fingerprintFromHash(hash), profile.trustedHostFingerprint); }
            catch { return false; }
          }
        });
      } catch { finish(new Error('connect')); }
    });
  }

  async function createPushAdapter({ profile, password, timeoutMs = 60000 }) {
    if (!profile || profile.transport !== 'sftp' || !profile.trustedHostFingerprint ||
        typeof password !== 'string' || !password) throw new Error('اتصال امن SFTP برای Push معتبر نیست.');
    return new Promise((resolve, reject) => {
      const client = new ClientClass();
      let settled = false, timer, sftp;
      const finish = error => {
        if (settled) return;
        settled = true; clearTimeout(timer);
        if (error) { try { client.end(); } catch {} reject(new Error('اتصال امن SFTP برای اجرای Push برقرار نشد.')); }
      };
      timer = setTimeout(() => finish(new Error('timeout')), timeoutMs);
      client.on('error', () => finish(new Error('connection')));
      client.on('ready', () => client.sftp((error, channel) => {
        if (error || !channel) return finish(new Error('sftp'));
        sftp = channel; clearTimeout(timer); settled = true;
        const call = (method, ...args) => new Promise((res, rej) => sftp[method](...args, (err, value) => err ? rej(err) : res(value)));
        const posix = require('node:path').posix;
        const root = posix.normalize(profile.remoteRoot);
        const stat = remotePath => call('lstat',remotePath);
        const assertSafePath = async (remotePath, allowMissingLeaf = true) => {
          const normalized = posix.normalize(remotePath);
          const relative = posix.relative(root,normalized);
          if (!relative || relative.startsWith('..') || posix.isAbsolute(relative)) throw new Error('Remote path escaped configured root.');
          let rootCursor = '/';
          for (const rootPart of root.split('/').filter(Boolean)) {
            rootCursor = posix.join(rootCursor,rootPart);
            const rootAttrs = await stat(rootCursor);
            if (!rootAttrs.isDirectory() || rootAttrs.isSymbolicLink()) throw new Error('Remote root path contains a symlink or non-directory.');
          }
          if (posix.normalize(rootCursor) !== root) throw new Error('Remote root is not canonical.');
          const parts = relative.split('/');
          let parent = root;
          for (const part of parts.slice(0,-1)) {
            parent = posix.join(parent,part);
            const attrs = await stat(parent);
            if (!attrs.isDirectory() || attrs.isSymbolicLink()) throw new Error('Remote parent is not a safe directory.');
          }
          const leaf = posix.join(parent,parts.at(-1));
          try {
            const attrs = await stat(leaf);
            if (!attrs.isFile() || attrs.isSymbolicLink()) throw new Error('Remote target is not a regular file.');
            return true;
          } catch (error) {
            if (error?.code === 2 && allowMissingLeaf) return false;
            throw error;
          }
        };
        const hash = async remotePath => {
          await assertSafePath(remotePath,false);
          const digest = crypto.createHash('sha256'); let size = 0;
          const source = sftp.createReadStream(remotePath);
          source.on('data', chunk => { digest.update(chunk); size += chunk.length; });
          await new Promise((res, rej) => { source.once('end',res); source.once('error',rej); });
          return { sha256:digest.digest('hex'), size };
        };
        resolve({
          exists: remotePath => assertSafePath(remotePath,true),
          assertSafePath,
          hash,
          upload: async (localPath, remotePath, token, options = {}) => {
            const temporary = remotePath + '.sync-tmp-' + token;
            try {
              if (await assertSafePath(temporary,true)) throw new Error('Temporary remote path already exists.');
              await new Promise((res, rej) => pipeline(fs.createReadStream(localPath), sftp.createWriteStream(temporary)).then(res, rej));
              const staged = await hash(temporary);
              if (staged.sha256 !== options.expectedSourceHash || staged.size !== options.expectedSourceSize) {
                throw new Error('Temporary remote upload verification failed.');
              }
              let exists = false;
              try { await call('lstat',remotePath); exists = true; }
              catch (error) { if (error?.code !== 2) throw error; }
              if (exists) {
                if (!options.expectedTargetHash || (await hash(remotePath)).sha256 !== options.expectedTargetHash) {
                  throw new Error('Remote target changed before replacement.');
                }
                await call('unlink',remotePath);
              } else if (options.expectedTargetHash) {
                throw new Error('Remote target disappeared before replacement.');
              }
              await call('rename',temporary,remotePath);
            } catch (error) {
              await call('unlink',temporary).catch(() => {});
              throw error;
            }
          },
          remove: async (remotePath, expectedHash) => {
            if ((await hash(remotePath)).sha256 !== expectedHash) throw new Error('Remote target changed before deletion.');
            return call('unlink',remotePath);
          },
          rename: async (from,to,expectedHash) => {
            if (await (async()=>{try{await call('lstat',to);return true;}catch(error){if(error?.code===2)return false;throw error;}})()) throw new Error('Remote rename destination already exists.');
            if ((await hash(from)).sha256 !== expectedHash) throw new Error('Remote source changed before rename.');
            return call('rename',from,to);
          },
          download: async (remotePath, sink) => {
            await assertSafePath(remotePath,false);
            await pipeline(sftp.createReadStream(remotePath),sink);
          },
          close: () => { try { client.end(); } catch {} }
        });
      }));
      try { client.connect({ host:profile.remoteHost, port:profile.port, username:profile.username, password,
        readyTimeout:timeoutMs, hostHash:'sha256',
        hostVerifier:hash=>{try{return fingerprintsMatch(fingerprintFromHash(hash),profile.trustedHostFingerprint);}catch{return false;}}
      }); } catch { finish(new Error('connect')); }
    });
  }

  async function createPullAdapter(options) {
    const adapter = await createPushAdapter(options);
    return { exists:adapter.exists, hash:adapter.hash, download:adapter.download, close:adapter.close };
  }

  return { testConnection, scanRemote, readRemoteFile, createPushAdapter, createPullAdapter };
}

module.exports = { fingerprintFromHash, fingerprintsMatch, createSftpConnector };
