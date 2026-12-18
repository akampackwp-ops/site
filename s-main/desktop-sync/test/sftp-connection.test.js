const test = require('node:test');
const assert = require('node:assert/strict');
const { EventEmitter } = require('node:events');
const fs = require('node:fs');
const { Readable, PassThrough, Writable } = require('node:stream');
const { fingerprintFromHash, createSftpConnector } = require('../src/sftp-connection');

const HOST_HASH = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

class FakeClient extends EventEmitter {
  connect(config) {
    this.config = config;
    const accepted = config.hostVerifier(HOST_HASH);
    queueMicrotask(() => {
      if (!accepted) this.emit('error', new Error('host key rejected'));
      else this.emit('ready');
    });
  }
  sftp(callback) {
    callback(null, {
      readdir: (remotePath, done) => {
        this.remotePath = remotePath;
        done(null, [{ filename: 'index.php' }, { filename: 'assets' }]);
      },
      createReadStream: remotePath => {
        this.readPath = remotePath;
        return Readable.from([Buffer.from('backup-content')]);
      }
    });
  }
  end() { this.ended = true; }
}

const profile = overrides => ({
  transport: 'sftp',
  remoteHost: 'host.example.test',
  port: 22,
  username: 'deploy',
  remoteRoot: '/var/www/site',
  trustedHostFingerprint: '',
  ...overrides
});

test('formats a SHA-256 host key fingerprint as OpenSSH SHA256 notation', () => {
  assert.match(fingerprintFromHash(HOST_HASH), /^SHA256:[A-Za-z0-9+/]{43}$/);
  assert.throws(() => fingerprintFromHash('not-a-hash'));
});

test('rejects a first-seen host key and returns the fingerprint for explicit review', async () => {
  const connector = createSftpConnector(FakeClient);
  const result = await connector.testConnection({ profile: profile(), password: 'secret' });
  assert.equal(result.code, 'HOST_KEY_UNTRUSTED');
  assert.equal(result.fingerprint, fingerprintFromHash(HOST_HASH));
});

test('connects only when the stored host fingerprint matches', async () => {
  const connector = createSftpConnector(FakeClient);
  const trusted = fingerprintFromHash(HOST_HASH);
  const result = await connector.testConnection({
    profile: profile({ trustedHostFingerprint: trusted }),
    password: 'secret'
  });
  assert.equal(result.ok, true);
  assert.equal(result.code, 'CONNECTED');
  assert.equal(result.remoteEntryCount, 2);
});

test('rejects a changed host key without authenticating', async () => {
  const connector = createSftpConnector(FakeClient);
  const result = await connector.testConnection({
    profile: profile({ trustedHostFingerprint: 'SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA' }),
    password: 'secret'
  });
  assert.equal(result.code, 'HOST_KEY_MISMATCH');
  assert.equal(result.ok, false);
});

test('does not attempt network connection without a saved credential', async () => {
  const connector = createSftpConnector(FakeClient);
  const result = await connector.testConnection({ profile: profile(), password: null });
  assert.equal(result.code, 'CREDENTIAL_MISSING');
});


test('reads backup content only after matching the pinned SFTP host key', async () => {
  const trusted = fingerprintFromHash(HOST_HASH);
  const connector = createSftpConnector(FakeClient);
  const sink = new PassThrough();
  const chunks = [];
  sink.on('data', chunk => chunks.push(chunk));
  await connector.readRemoteFile({
    profile: profile({ trustedHostFingerprint: trusted }),
    password: 'secret',
    remotePath: '/var/www/site/backup.bin',
    sink
  });
  assert.equal(Buffer.concat(chunks).toString(), 'backup-content');
});

test('rejects unsafe remote backup paths before connecting', async () => {
  const trusted = fingerprintFromHash(HOST_HASH);
  const connector = createSftpConnector(FakeClient);
  await assert.rejects(connector.readRemoteFile({
    profile: profile({ trustedHostFingerprint: trusted }),
    password: 'secret',
    remotePath: '/var/www/../outside',
    sink: new PassThrough()
  }), /درخواست Backup ریموت SFTP معتبر نیست/);
});


test('creates a host-key-pinned SFTP adapter for guarded upload, hash, rename and delete', async () => {
  const files=new Map([['/root/old.txt',Buffer.from('old-content')]]);
  let clientInstance;
  class PushClient extends EventEmitter {
    constructor(){super();clientInstance=this;}
    connect(config){this.config=config;const accepted=config.hostVerifier(HOST_HASH);queueMicrotask(()=>accepted?this.emit('ready'):this.emit('error',new Error('host rejected')));}
    sftp(callback){
      const attrs=p=>({size:files.get(p)?.length||0,isDirectory:()=>p==='/root',isSymbolicLink:()=>false,isFile:()=>p!=='/root'});
      callback(null,{
        lstat:(p,done)=>(p==='/root'||files.has(p))?done(null,attrs(p)):done(Object.assign(new Error('missing'),{code:2})),
        createReadStream:p=>Readable.from([files.get(p)||Buffer.alloc(0)]),
        createWriteStream:p=>new Writable({write(chunk,enc,done){const old=files.get(p)||Buffer.alloc(0);files.set(p,Buffer.concat([old,chunk]));done();}}),
        unlink:(p,done)=>{files.delete(p);done(null);},
        rename:(from,to,done)=>{if(!files.has(from)||files.has(to))return done(new Error('rename failed'));files.set(to,files.get(from));files.delete(from);done(null);}
      });
    }
    end(){this.ended=true;}
  }
  const connector=createSftpConnector(PushClient);
  const adapter=await connector.createPushAdapter({profile:profile({remoteRoot:'/root',trustedHostFingerprint:fingerprintFromHash(HOST_HASH)}),password:'secret'});
  assert.equal(await adapter.exists('/root/old.txt'),true);
  assert.equal((await adapter.hash('/root/old.txt')).sha256,require('node:crypto').createHash('sha256').update('old-content').digest('hex'));
  await adapter.rename('/root/old.txt','/root/new.txt',require('node:crypto').createHash('sha256').update('old-content').digest('hex'));
  assert.equal(files.has('/root/old.txt'),false);
  assert.equal(files.get('/root/new.txt').toString(),'old-content');
  adapter.close();
  assert.equal(clientInstance.config.hostHash,'sha256');
  assert.equal(clientInstance.ended,true);
});


test('read-only Pull adapter verifies pinned host key and streams remote files to disk', async t => {
  const fsp=require('node:fs/promises');
  const os=require('node:os');
  const path=require('node:path');
  const files=new Map([['/root/assets.txt',Buffer.from('pull-content')]]);
  class PullClient extends EventEmitter {
    connect(config){const accepted=config.hostVerifier(HOST_HASH);queueMicrotask(()=>accepted?this.emit('ready'):this.emit('error',new Error('host rejected')));}
    sftp(callback){
      const attrs=p=>({isDirectory:()=>p==='/root',isSymbolicLink:()=>false,isFile:()=>p!=='/root'});
      callback(null,{
        lstat:(p,done)=>(p==='/root'||files.has(p))?done(null,attrs(p)):done(Object.assign(new Error('missing'),{code:2})),
        createReadStream:p=>Readable.from([files.get(p)||Buffer.alloc(0)])
      });
    }
    end(){}
  }
  const connector=createSftpConnector(PullClient);
  const adapter=await connector.createPullAdapter({profile:profile({remoteRoot:'/root',trustedHostFingerprint:fingerprintFromHash(HOST_HASH)}),password:'secret'});
  assert.equal(typeof adapter.upload,'undefined');
  assert.equal((await adapter.hash('/root/assets.txt')).sha256,require('node:crypto').createHash('sha256').update('pull-content').digest('hex'));
  const root=await fsp.mkdtemp(path.join(os.tmpdir(),'sftp-pull-'));
  const destination=path.join(root,'file.tmp');
  const sink=require('node:fs').createWriteStream(destination,{flags:'wx'});
  const writing=require('node:stream/promises').finished(sink);
  await adapter.download('/root/assets.txt',sink);
  await writing;
  assert.equal(await fsp.readFile(destination,'utf8'),'pull-content');
  adapter.close();
});
