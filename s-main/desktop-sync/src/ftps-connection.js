const { Client } = require('basic-ftp');
const { scanRemoteRoot } = require('./remote-scanner');

function createFtpsConnector(ClientClass = Client) {
  async function testConnection({ profile, password, timeoutMs = 20000 }) {
    if (!profile || profile.transport !== 'ftps' || !profile.remoteHost || !profile.remoteRoot || !profile.username) {
      return { ok: false, code: 'PROFILE_INCOMPLETE', message: 'اطلاعات اتصال FTPS کامل نیست.' };
    }
    if (typeof password !== 'string' || !password) {
      return { ok: false, code: 'CREDENTIAL_MISSING', message: 'برای این سایت رمز اتصال ذخیره نشده است.' };
    }
    if (!Number.isInteger(timeoutMs) || timeoutMs < 1000 || timeoutMs > 60000) {
      throw new Error('محدودیت زمانی اتصال معتبر نیست.');
    }
    const client = new ClientClass(timeoutMs);
    client.ftp.verbose = false;
    try {
      const access = client.access({
        host: profile.remoteHost, port: profile.port, user: profile.username, password,
        secure: true,
        secureOptions: { rejectUnauthorized: true, servername: profile.remoteHost, minVersion: 'TLSv1.2' }
      });
      let timer;
      try {
        await Promise.race([access, new Promise((_, reject) => {
          timer = setTimeout(() => reject(Object.assign(new Error('FTPS timeout'), { code: 'ETIMEDOUT' })), timeoutMs);
        })]);
      } finally { clearTimeout(timer); }
      const entries = await client.list(profile.remoteRoot);
      return { ok: true, code: 'CONNECTED', remoteEntryCount: Array.isArray(entries) ? entries.length : 0,
        message: 'اتصال FTPS با گواهی معتبر برقرار شد و مسیر مقصد قابل خواندن است.' };
    } catch (error) {
      const code = error && typeof error.code === 'string' ? error.code : '';
      const message = error?.message || '';
      if (code === 'ETIMEDOUT' || /timeout|timed out/i.test(message))
        return { ok: false, code: 'TIMEOUT', message: 'مهلت اتصال FTPS تمام شد؛ میزبان یا شبکه پاسخ نداد.' };
      if (/CERT_|TLS|SSL|certificate|self.signed|hostname/i.test(code + ' ' + message))
        return { ok: false, code: 'TLS_CERTIFICATE_INVALID', message: 'اعتبار گواهی TLS تأیید نشد؛ گواهی، نام دامنه و زنجیره اعتماد را بررسی کن.' };
      if (/530|login|auth|credentials/i.test(message + ' ' + code))
        return { ok: false, code: 'AUTH_FAILED', message: 'ورود به FTPS ناموفق بود؛ نام کاربری و رمز را بررسی کن.' };
      if (/550|directory|not found|path/i.test(message))
        return { ok: false, code: 'REMOTE_ROOT_UNAVAILABLE', message: 'ورود انجام شد اما مسیر مقصد قابل خواندن نیست؛ مسیر و مجوزها را بررسی کن.' };
      return { ok: false, code: 'CONNECTION_FAILED', message: 'اتصال FTPS برقرار نشد؛ میزبان، پورت، TLS و تنظیمات ورود را بررسی کن.' };
    } finally { try { client.close(); } catch {} }
  }

  async function scanRemote({ profile, password, policy, timeoutMs = 30000 }) {
    if (!profile || profile.transport !== 'ftps') throw new Error('پروفایل FTPS معتبر نیست.');
    if (typeof password !== 'string' || !password) throw new Error('رمز اتصال ذخیره نشده است.');
    const client = new ClientClass(timeoutMs); client.ftp.verbose = false;
    try {
      await client.access({ host:profile.remoteHost, port:profile.port, user:profile.username, password, secure:true,
        secureOptions:{ rejectUnauthorized:true, servername:profile.remoteHost, minVersion:'TLSv1.2' } });
      const adapter = {
        list: async dir => (await client.list(dir)).map(x => ({ name:x.name, type:x.isDirectory?'directory':x.isSymbolicLink?'symlink':x.isFile?'file':'other', size:x.size, mtimeMs:x.modifiedAt instanceof Date?x.modifiedAt.getTime():null })),
        readStream: async (file, sink) => { await client.downloadTo(sink, file); }
      };
      return await scanRemoteRoot(adapter, profile.remoteRoot, policy);
    } catch { throw new Error('اسکن ریموت FTPS کامل نشد؛ اتصال TLS، مسیر مقصد و مجوز خواندن را بررسی کن.'); }
    finally { try { client.close(); } catch {} }
  }


  async function readRemoteFile({ profile, password, remotePath, sink, timeoutMs = 30000 }) {
    if (!profile || profile.transport !== 'ftps' || typeof remotePath !== 'string' ||
        !remotePath.startsWith('/') || remotePath.includes('\\\\') ||
        remotePath.split('/').includes('..') || typeof password !== 'string' ||
        !password || !sink || typeof sink.write !== 'function') {
      throw new Error('درخواست Backup ریموت FTPS معتبر نیست.');
    }
    const client = new ClientClass(timeoutMs);
    client.ftp.verbose = false;
    let timer;
    try {
      const access = client.access({
        host: profile.remoteHost, port: profile.port, user: profile.username, password,
        secure: true,
        secureOptions: { rejectUnauthorized: true, servername: profile.remoteHost, minVersion: 'TLSv1.2' }
      });
      try {
        await Promise.race([access, new Promise((_, reject) => {
          timer = setTimeout(() => reject(new Error('timeout')), timeoutMs);
        })]);
      } finally { clearTimeout(timer); }
      await client.downloadTo(sink, remotePath);
      if (!sink.writableEnded) sink.end();
    } catch {
      sink.destroy();
      throw new Error('خواندن امن فایل برای Backup از FTPS ناموفق بود؛ TLS و مجوز خواندن را بررسی کن.');
    } finally {
      clearTimeout(timer);
      try { client.close(); } catch {}
    }
  }

  async function createPushAdapter({ profile, password, timeoutMs = 60000 }) {
    if (!profile || profile.transport !== 'ftps' || typeof password !== 'string' || !password) {
      throw new Error('اتصال امن FTPS برای Push معتبر نیست.');
    }
    const client = new ClientClass(timeoutMs); client.ftp.verbose = false;
    try {
      await client.access({ host:profile.remoteHost, port:profile.port, user:profile.username, password,
        secure:true, secureOptions:{rejectUnauthorized:true,servername:profile.remoteHost,minVersion:'TLSv1.2'} });
      const posix=require('node:path').posix;
      const root=posix.normalize(profile.remoteRoot);
      const entryAt=async(parent,name)=>{
        const entries=await client.list(parent);
        return entries.find(entry=>entry.name===name)||null;
      };
      const assertSafePath=async(remotePath,allowMissingLeaf=true)=>{
        const normalized=posix.normalize(remotePath);
        const relative=posix.relative(root,normalized);
        if(!relative||relative.startsWith('..')||posix.isAbsolute(relative))throw new Error('Remote path escaped configured root.');
        let rootCursor='/';
        for(const rootPart of root.split('/').filter(Boolean)){
          const rootEntry=await entryAt(rootCursor,rootPart);
          if(!rootEntry||!rootEntry.isDirectory||rootEntry.isSymbolicLink)throw new Error('Remote root path contains a symlink or non-directory.');
          rootCursor=posix.join(rootCursor,rootPart);
        }
        if(posix.normalize(rootCursor)!==root)throw new Error('Remote root is not canonical.');
        const parts=relative.split('/');
        let parent=root;
        for(const part of parts.slice(0,-1)){
          const entry=await entryAt(parent,part);
          if(!entry||!entry.isDirectory||entry.isSymbolicLink)throw new Error('Remote parent is not a safe directory.');
          parent=posix.join(parent,part);
        }
        const leaf=await entryAt(parent,parts.at(-1));
        if(!leaf){if(allowMissingLeaf)return false;throw new Error('Remote file is missing.');}
        if(!leaf.isFile||leaf.isSymbolicLink)throw new Error('Remote target is not a regular file.');
        return true;
      };
      const hash = async remotePath => {
        await assertSafePath(remotePath,false);
        const { PassThrough, Transform, Writable } = require('node:stream');
        const { pipeline } = require('node:stream/promises');
        const pass = new PassThrough(); const digest = require('node:crypto').createHash('sha256'); let size=0;
        const meter = new Transform({transform(chunk,enc,cb){digest.update(chunk);size+=chunk.length;cb(null,chunk);}});
        const reading = pipeline(pass,meter,new Writable({write(chunk,encoding,callback){callback();}}));
        try {
          await client.downloadTo(pass,remotePath);
          if(!pass.writableEnded)pass.end();
          await reading;
        } catch(error) {
          pass.destroy();
          await reading.catch(()=>{});
          throw error;
        }
        return {sha256:digest.digest('hex'),size};
      };
      const exists = remotePath => assertSafePath(remotePath,true);
      return {
        exists, hash,
        assertSafePath, exists, hash,
        upload: async (localPath,remotePath,token,options={}) => {
          const temporary=remotePath+'.sync-tmp-'+token;
          try {
            if(await assertSafePath(temporary,true))throw new Error('Temporary remote path already exists.');
            await client.uploadFrom(localPath,temporary);
            const staged=await hash(temporary);
            if(staged.sha256!==options.expectedSourceHash||staged.size!==options.expectedSourceSize)throw new Error('Temporary remote upload verification failed.');
            if (await exists(remotePath)) {
              if (!options.expectedTargetHash || (await hash(remotePath)).sha256!==options.expectedTargetHash) {
                throw new Error('Remote target changed before replacement.');
              }
              await client.remove(remotePath);
            } else if (options.expectedTargetHash) {
              throw new Error('Remote target disappeared before replacement.');
            }
            await client.rename(temporary,remotePath);
          } catch(error) {
            try { if(await exists(temporary)) await client.remove(temporary); } catch {}
            throw error;
          }
        },
        remove: async (remotePath,expectedHash) => {
          if (!(await assertSafePath(remotePath,false)) || (await hash(remotePath)).sha256!==expectedHash) throw new Error('Remote target changed before deletion.');
          return client.remove(remotePath);
        },
        rename: async (from,to,expectedHash) => {
          await assertSafePath(from,false);
          if (await exists(to)) throw new Error('Remote rename destination already exists.');
          if ((await hash(from)).sha256!==expectedHash) throw new Error('Remote source changed before rename.');
          return client.rename(from,to);
        },
        download: async (remotePath,sink) => {
          await assertSafePath(remotePath,false);
          await client.downloadTo(sink,remotePath);
          if(!sink.writableEnded)sink.end();
        },
        close: () => { try { client.close(); } catch {} }
      };
    } catch {
      try { client.close(); } catch {}
      throw new Error('اتصال امن FTPS برای اجرای Push برقرار نشد؛ TLS و مجوز نوشتن مقصد را بررسی کن.');
    }
  }

  async function createPullAdapter(options) {
    const adapter = await createPushAdapter(options);
    return { exists:adapter.exists, hash:adapter.hash, download:adapter.download, close:adapter.close };
  }

  return { testConnection, scanRemote, readRemoteFile, createPushAdapter, createPullAdapter };
}
module.exports = { createFtpsConnector };
