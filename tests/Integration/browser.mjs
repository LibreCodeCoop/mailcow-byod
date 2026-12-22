// Cliques reais na área do cliente, em Chrome headless via CDP. Roda depois do run.php.
import {spawn, execFileSync} from 'node:child_process';
import {mkdtempSync, rmSync, writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';

const BASE = 'http://127.0.0.1:18080';
const profile = mkdtempSync(join(tmpdir(), 'smc-'));
const chrome = spawn(process.argv[2], ['--headless=new', '--remote-debugging-port=0', '--host-resolver-rules=MAP mail.test 172.31.250.53', '--user-data-dir=' + profile, 'about:blank'], {stdio: ['ignore', 'ignore', 'pipe']});
const endpoint = await new Promise((resolve, reject) => {
    let text = '';
    chrome.stderr.on('data', d => { text += d; const m = text.match(/ws:\/\/(\S+?)\//); if (m) resolve(m[1]); });
    setTimeout(() => reject(new Error('Chrome não iniciou: ' + text)), 20000).unref();
});
const [target] = (await (await fetch('http://' + endpoint + '/json')).json()).filter(t => t.type === 'page');
const ws = new WebSocket(target.webSocketDebuggerUrl);
await new Promise(r => { ws.onopen = r; });
let next = 0;
const waiting = new Map();
const errors = [];
ws.onmessage = e => {
    const m = JSON.parse(e.data);
    if (m.id) waiting.get(m.id)(m);
    if (m.method === 'Runtime.exceptionThrown') errors.push(m.params.exceptionDetails.exception?.description ?? m.params.exceptionDetails.text);
};
const send = (method, params = {}) => new Promise(r => { waiting.set(++next, r); ws.send(JSON.stringify({id: next, method, params})); });
const js = async expression => {
    const r = await send('Runtime.evaluate', {expression, awaitPromise: true, returnByValue: true, userGesture: true});
    if (r.result?.exceptionDetails) throw new Error(expression + ': ' + JSON.stringify(r.result.exceptionDetails));
    return r.result?.result?.value;
};
const until = async (name, expression) => {
    for (let i = 0; i < 250; i++) {
        try { if (await js(expression)) { console.log('  ok  navegador: ' + name); return; } } catch { /* página trocando */ }
        await new Promise(r => setTimeout(r, 150));
    }
    throw new Error('FALHA navegador: ' + name + ' | ' + await js("document.querySelector('#mailcow-service')?.innerText ?? document.body.innerText.slice(0, 800)"));
};
const fake = data => JSON.parse(execFileSync('docker', ['compose', '-f', join(import.meta.dirname, 'docker-compose.yml'), 'exec', '-T', 'fake', 'php', '-r',
    'echo file_get_contents("http://127.0.0.1/__test", false, stream_context_create(["http" => ["method" => "POST", "header" => "Content-Type: application/json", "content" => $argv[1]]]));',
    '--', JSON.stringify(data)]));
const dns = records => fake({dns: records});
const TOKEN = 'token-de-teste-do-cloudflare';
const inBox = (domain, rest) => `[...document.querySelectorAll('[data-domain]')].find(b => b.innerText.includes('${domain}'))${rest}`;
const preview = domain => js(`(() => { const b = ${inBox(domain, '')}; b.querySelector('[data-auto]').open = true; b.querySelector('[data-token]').value = '${TOKEN}'; b.querySelector('[data-action=preview]').click(); })()`);

let code = 0;
try {
    await send('Runtime.enable');
    await send('Page.enable');
    await send('Emulation.setFocusEmulationEnabled', {enabled: true});
    await send('Browser.grantPermissions', {origin: BASE, permissions: ['clipboardReadWrite', 'clipboardSanitizedWrite']});
    dns({'cliente.example': ['v=spf1 include:outro.example ~all'], '_dmarc.cliente.example': [], 'dkim._domainkey.cliente.example': []});
    await send('Page.navigate', {url: BASE + '/login'});
    await until('página de login', "typeof FOSSBilling === 'object' && !!FOSSBilling.api");
    await js("new Promise((ok, no) => FOSSBilling.api.guest.post('client/login', {email: 'bia@example.com', password: 'Teste12345'}, ok, no)).then(() => true)");
    await send('Page.navigate', {url: BASE + '/order/service/manage/2'});
    await until('tabela abre sozinha com pendências', "document.querySelector('[data-dns]')?.open && document.querySelectorAll('[data-record]').length === 7");
    await until('prioridade do MX separada', "[...document.querySelectorAll('[data-record=MX] code')].map(c => c.innerText).join() === 'cliente.example,10,mail.test'");
    // Largura e botões do tema de produção, onde o nome já quebrou letra a letra
    await js("(() => { const s = document.createElement('style'); s.textContent = '#mailcow-service{width:775px} #mailcow-service .btn{padding:10px 20px;border-radius:99px}'; document.head.append(s); })()");
    await until('nomes em uma linha só', "[...document.querySelectorAll('[data-record]')].every(r => r.querySelector('code').offsetHeight < 30)");
    await until('SPF existente é mantido', "document.querySelector('[data-records]').innerText.includes('v=spf1 mx include:outro.example ~all')");
    await js("document.querySelectorAll('[data-records] [data-action=copy]')[3].click()");
    await until('botão copiar', "document.querySelectorAll('[data-records] [data-action=copy]')[3].innerText === 'Copiado' && navigator.clipboard.readText().then(t => t === 'v=spf1 mx include:outro.example ~all')");
    await js("navigator.clipboard.writeText = () => Promise.reject(new Error('bloqueado')); document.querySelectorAll('[data-records] [data-action=copy]')[1].click()");
    await until('copiar com clipboard bloqueado', "navigator.clipboard.readText().then(t => t === 'mail.test')");
    if (process.env.SCREENSHOT) {
        await send('Emulation.setDeviceMetricsOverride', {width: 1200, height: 1500, deviceScaleFactor: 1, mobile: false});
        writeFileSync(process.env.SCREENSHOT, Buffer.from((await send('Page.captureScreenshot', {captureBeyondViewport: true})).result.data, 'base64'));
    }
    dns({'cliente.example': ['v=spf1 mx include:outro.example ~all']});
    await js("document.querySelector('[data-action=records]').click()");
    await until('conferir de novo atualiza', "document.querySelector('[data-summary]').innerText.startsWith('3 ')");
    fake({zones: {'cliente.example': [{type: 'MX', name: 'cliente.example', content: 'mx.antigo.example', priority: 5}, {type: 'TXT', name: 'cliente.example', content: 'v=spf1 include:outro.example ~all'}],
        'auto.example': []}});
    await preview('cliente.example');
    await until('prévia do Cloudflare', inBox('cliente.example', ".querySelector('[data-replace-mx]')") + " && document.querySelector('[data-change=delete]').innerText.includes('mx.antigo.example') && document.querySelector('[data-change=update]').innerText.includes('Para: v=spf1 mx include:outro.example ~all')");
    if (process.env.SCREENSHOT2) writeFileSync(process.env.SCREENSHOT2, Buffer.from((await send('Page.captureScreenshot', {captureBeyondViewport: true})).result.data, 'base64'));
    await js("document.querySelector('[data-action=apply]').click()");
    await until('aplica sem trocar o MX', "document.querySelector('[data-plan]').innerText.includes('O MX não foi trocado') && document.querySelector('[data-token]').value === ''");
    if (!fake({}).zones['cliente.example'].includes('MX cliente.example mx.antigo.example')) throw new Error('FALHA navegador: MX trocado sem confirmação');
    await js("document.querySelector('form[data-add] input').value = 'novo.example'; document.querySelector('form[data-add] button').click()");
    await until('adicionar domínio', "[...document.querySelectorAll('[data-domain]')].some(b => b.innerText.includes('novo.example') && b.querySelector('[data-action=verify]'))");
    const [host, value] = await js("[...document.querySelector('[data-action=verify]').closest('[data-domain]').querySelectorAll('[data-copy]')].map(b => b.dataset.copy)");
    dns({[host]: [value]});
    await js("document.querySelector('[data-action=verify]').click()");
    await until('verificar domínio', "document.querySelectorAll('[data-dns]').length === 2");
    await js("document.querySelector('[data-action=login]').click()");
    let panel;
    for (let i = 0; i < 60 && !panel; i++) {
        await new Promise(r => setTimeout(r, 150));
        panel = (await (await fetch('http://' + endpoint + '/json')).json()).find(t => t.type === 'page' && /^(painel de fb-|login recusado)/.test(t.title));
    }
    if (!panel?.title.startsWith('painel de fb-2-')) throw new Error('FALHA navegador: painel com um clique (' + panel?.title + ')');
    console.log('  ok  navegador: painel com um clique');
    await fetch('http://' + endpoint + '/json/close/' + panel.id);
    await js("document.querySelector('[data-action=password]').closest('details').open = true; document.querySelector('[data-action=password]').click()");
    await until('senha do painel', "document.querySelector('[data-password] code')?.innerText.length >= 20");
    await js("document.querySelector('[data-password] [data-action=copy]').click()");
    await until('copiar senha', "navigator.clipboard.readText().then(t => t === document.querySelector('[data-password] code').innerText)");
    await js("(() => { const b = [...document.querySelectorAll('[data-domain]')].find(b => b.innerText.includes('novo.example')).querySelector('[data-action=remove]'); b.click(); b.click(); })()");
    await until('remover domínio', "document.querySelectorAll('[data-domain]').length === 1");
    await js("document.querySelector('form[data-add] input').value = 'auto.example'; document.querySelector('form[data-add] button').click()");
    await until('adicionar domínio para o modo automático', inBox('auto.example', ".querySelector('[data-action=verify]')"));
    await preview('auto.example');
    await until('prévia inclui a verificação', inBox('auto.example', ".querySelector('[data-plan]').innerText.includes('_mail-verify.auto.example')"));
    await js(inBox('auto.example', ".querySelector('[data-action=apply]').click()"));
    await until('verifica e configura em um passo', inBox('auto.example', ".querySelector('[data-plan]').innerText.includes('Registros gravados')"));
    const zone = fake({}).zones['auto.example'];
    if (!zone.includes('MX auto.example mail.test') || !zone.includes('TXT dkim._domainkey.auto.example "v=DKIM1;k=rsa;t=s;s=email;p=CHAVE"')) throw new Error('FALHA navegador: zona incompleta ' + zone.join(' | '));
    if (errors.length) throw new Error('Erros de JavaScript: ' + errors.join('\n'));
} catch (e) {
    console.error(e.message);
    code = 1;
} finally {
    chrome.kill();
    await new Promise(r => chrome.once('exit', r));
    rmSync(profile, {recursive: true, force: true, maxRetries: 5});
}
process.exit(code);
