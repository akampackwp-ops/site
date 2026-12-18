const test = require('node:test');
const assert = require('node:assert/strict');
const { PassThrough } = require('node:stream');
const fs = require('node:fs/promises');
const crypto = require('node:crypto');
const { createFtpsConnector } = require('../src/ftps-connection');
class FakeClient {
  constructor() { this.ftp = { verbose: false }; }
  async access(options) { this.options = options; if (FakeClient.failure) throw FakeClient.failure; }
  async list(path) { this.remotePath = path; return [{ name: 'index.php' }, { name: 'assets' }]; }
  async downloadTo(sink, remotePath) { this.downloadPath = remotePath; sink.end('remote-backup'); }
  close() { this.closed = true; }
}
const profile = overrides => ({ transport: 'ftps', remoteHost: 'host.example.test', port: 21, username: 'deploy', remoteRoot: '/public_html', ...overrides });
test('uses explicit TLS with strict certificate validation and lists only remote root', async () => {
  FakeClient.failure = null; let instance;
  class InspectClient extends FakeClient { constructor(...args) { super(...args); instance = this; } }
  const result = await createFtpsConnector(InspectClient).testConnection({ profile: profile(), password: 'secret' });
  assert.equal(result.ok, true); assert.equal(result.remoteEntryCount, 2);
  assert.equal(instance.options.secure, true); assert.equal(instance.options.secureOptions.rejectUnauthorized, true);
  assert.equal(instance.options.secureOptions.minVersion, 'TLSv1.2');
  assert.equal(instance.options.secureOptions.servername, 'host.example.test');
  assert.equal(instance.remotePath, '/public_html'); assert.equal(instance.closed, true);
});
test('rejects missing credential', async () => {
  const result = await createFtpsConnector(FakeClient).testConnection({ profile: profile(), password: '' });
  assert.equal(result.code, 'CREDENTIAL_MISSING');
});
test('fails closed when TLS certificate is rejected', async () => {
  FakeClient.failure = Object.assign(new Error('certificate verify failed'), { code: 'CERT_HAS_EXPIRED' });
  const result = await createFtpsConnector(FakeClient).testConnection({ profile: profile(), password: 'secret' });
  assert.equal(result.code, 'TLS_CERTIFICATE_INVALID'); FakeClient.failure = null;
});
test('reports timeout without exposing raw error', async () => {
  FakeClient.failure = Object.assign(new Error('socket timeout'), { code: 'ETIMEDOUT' });
  const result = await createFtpsConnector(FakeClient).testConnection({ profile: profile(), password: 'secret' });
  assert.equal(result.code, 'TIMEOUT'); assert.equal(result.message.includes('socket timeout'), false); FakeClient.failure = null;
});
test('refuses plaintext FTP profiles', async () => {
  const result = await createFtpsConnector(FakeClient).testConnection({ profile: profile({ transport: 'ftp' }), password: 'secret' });
  assert.equal(result.code, 'PROFILE_INCOMPLETE');
});


test('downloads a remote backup over validated FTPS TLS', async () => {
  let instance;
  class InspectClient extends FakeClient { constructor(...args) { super(...args); instance = this; } }
  const sink = new PassThrough();
  const chunks = [];
  sink.on('data', chunk => chunks.push(chunk));
  await createFtpsConnector(InspectClient).readRemoteFile({
    profile: profile(), password: 'secret',
    remotePath: '/public_html/assets/item.bin', sink
  });
  assert.equal(Buffer.concat(chunks).toString(), 'remote-backup');
  assert.equal(instance.options.secure, true);
  assert.equal(instance.options.secureOptions.rejectUnauthorized, true);
  assert.equal(instance.options.secureOptions.minVersion, 'TLSv1.2');
  assert.equal(instance.downloadPath, '/public_html/assets/item.bin');
  assert.equal(instance.closed, true);
});

test('rejects unsafe FTPS backup paths before download', async () => {
  await assert.rejects(createFtpsConnector(FakeClient).readRemoteFile({
    profile: profile(), password: 'secret',
    remotePath: '/public_html/../outside', sink: new PassThrough()
  }), /درخواست Backup ریموت FTPS معتبر نیست/);
});


test('creates a TLS-verified FTPS adapter for upload, hash, rename and delete', async () => {
  const files=new Map([['/root/old.txt',Buffer.from('old-content')]]);
  let instance;
  class PushClient extends FakeClient {
    constructor(...args){super(...args);instance=this;}
    async list(p){
      if(p==='/')return [{name:'root',isDirectory:true,isSymbolicLink:false,isFile:false}];
      return [...files.keys()].filter(file=>require('node:path').posix.dirname(file)===p).map(file=>({
        name:require('node:path').posix.basename(file),isDirectory:false,isSymbolicLink:false,isFile:true
      }));
    }
    async size(p){if(!files.has(p))throw new Error('550 file unavailable');return files.get(p).length;}
    async downloadTo(sink,p){if(!files.has(p))throw new Error('550 file unavailable');await new Promise((resolve,reject)=>{sink.once('error',reject);sink.end(files.get(p),resolve);});}
    async uploadFrom(local,p){files.set(p,await fs.readFile(local));}
    async remove(p){if(!files.has(p))throw new Error('550 file unavailable');files.delete(p);}
    async rename(from,to){if(!files.has(from)||files.has(to))throw new Error('rename failed');files.set(to,files.get(from));files.delete(from);}
  }
  const connector=createFtpsConnector(PushClient);
  const adapter=await connector.createPushAdapter({profile:profile({remoteRoot:'/root'}),password:'secret'});
  assert.equal(await adapter.exists('/root/old.txt'),true);
  assert.equal((await adapter.hash('/root/old.txt')).sha256,crypto.createHash('sha256').update('old-content').digest('hex'));
  await adapter.rename('/root/old.txt','/root/new.txt',crypto.createHash('sha256').update('old-content').digest('hex'));
  assert.equal(files.has('/root/old.txt'),false);
  assert.equal(files.get('/root/new.txt').toString(),'old-content');
  adapter.close();
  assert.equal(instance.options.secure,true);
  assert.equal(instance.options.secureOptions.rejectUnauthorized,true);
  assert.equal(instance.options.secureOptions.minVersion,'TLSv1.2');
  assert.equal(instance.closed,true);
});


test('read-only Pull adapter streams remote files to disk using strict FTPS TLS', async t => {
  const os=require('node:os');
  const path=require('node:path');
  const files=new Map([['/root/assets.txt',Buffer.from('pull-content')]]);
  let instance;
  class PullClient extends FakeClient {
    constructor(...args){super(...args);instance=this;}
    async list(p){
      if(p==='/')return [{name:'root',isDirectory:true,isSymbolicLink:false,isFile:false}];
      return [...files.keys()].filter(file=>require('node:path').posix.dirname(file)===p).map(file=>({
        name:require('node:path').posix.basename(file),isDirectory:false,isSymbolicLink:false,isFile:true
      }));
    }
    async downloadTo(sink,p){if(!files.has(p))throw new Error('550 file unavailable');sink.write(files.get(p));}
  }
  const adapter=await createFtpsConnector(PullClient).createPullAdapter({profile:profile({remoteRoot:'/root'}),password:'secret'});
  assert.equal(typeof adapter.upload,'undefined');
  assert.equal((await adapter.hash('/root/assets.txt')).sha256,crypto.createHash('sha256').update('pull-content').digest('hex'));
  const root=await fs.mkdtemp(path.join(os.tmpdir(),'ftps-pull-'));
  const destination=path.join(root,'file.tmp');
  const sink=new PassThrough();
  const chunks=[];
  sink.on('data',chunk=>chunks.push(chunk));
  await adapter.download('/root/assets.txt',sink);
  await fs.writeFile(destination,Buffer.concat(chunks));
  assert.equal(await fs.readFile(destination,'utf8'),'pull-content');
  assert.equal(instance.options.secure,true);
  assert.equal(instance.options.secureOptions.rejectUnauthorized,true);
  assert.equal(instance.options.secureOptions.minVersion,'TLSv1.2');
  adapter.close();
});
