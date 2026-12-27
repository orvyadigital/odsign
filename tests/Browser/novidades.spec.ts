import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { env, php, root } from './env.mjs';
import { DESKTOP, PHONE, expect, login, newAccount, sendEnvelope, test } from './support';
import { sideways } from './telas';

/** Os convites das novidades pelo WhatsApp: no Início, no cadastro e na tela depois de assinar. */

test('no Início, o convite vem depois do convite do celular e some com Agora não', async ({ visit }) => {
    const { email } = await newAccount();
    const page = await visit(DESKTOP);
    await login(page, email);
    const news = page.getByText('Receber novidades do ODSign pelo WhatsApp?');
    await expect(news).toHaveCount(0);
    await page.getByRole('button', { name: 'Agora não' }).click();
    await expect(news).toBeVisible();
    if (process.env.FOTOS) await page.screenshot({ path: `${process.env.FOTOS}/inicio.png` });
    await page.setViewportSize({ width: 390, height: 800 });
    expect(await sideways(page)).toBe(0);
    if (process.env.FOTOS) await page.screenshot({ path: `${process.env.FOTOS}/inicio-390.png` });
    await page.getByRole('button', { name: 'Agora não' }).click();
    await expect(news).toHaveCount(0);
    await page.reload();
    await expect(page.locator('main h1')).toBeVisible();
    await expect(news).toHaveCount(0);
});

test('no Início, Aceitar sem o celular confirmado leva a confirmá-lo', async ({ visit }) => {
    const { email } = await newAccount();
    const page = await visit(PHONE);
    await login(page, email);
    await page.getByRole('button', { name: 'Agora não' }).click();
    await page.getByRole('button', { name: 'Aceitar' }).click();
    await page.waitForURL('**/confirmar-celular');
});

test('no cadastro, a caixa vem desmarcada', async ({ visit }) => {
    const page = await visit(PHONE);
    await page.goto('/cadastro');
    await page.getByLabel(/^E-mail/).fill('novidades@example.com');
    await page.keyboard.press('Enter');
    const box = page.getByRole('checkbox', { name: /novidades e ofertas do ODSign/ });
    await expect(box).not.toBeChecked();
    expect(await sideways(page)).toBe(0);
    if (process.env.FOTOS) await page.screenshot({ path: `${process.env.FOTOS}/cadastro-390.png`, fullPage: true });
});

test('depois de assinar, a pessoa digita o próprio celular e recebe o código', async ({ visit }) => {
    const [link] = await sendEnvelope({ people: [{ email: 'sem-conta@example.com' }, { email: 'outra@example.com' }], signed: 1 });
    const page = await visit(PHONE);
    await page.goto(link);
    const open = page.getByRole('button', { name: 'Quero receber' });
    await expect(open).toBeVisible();
    if (process.env.FOTOS) await page.screenshot({ path: `${process.env.FOTOS}/assinou-390.png`, fullPage: true });
    await open.click();
    const phone = page.getByLabel(/^Seu celular com WhatsApp/);
    await expect(phone).toHaveValue('');
    const name = page.getByLabel(/^Seu nome/);
    await expect(name).toHaveValue('');
    await name.fill('Ana Souza');
    expect(await sideways(page)).toBe(0);
    if (process.env.FOTOS) await page.screenshot({ path: `${process.env.FOTOS}/assinou-celular-390.png`, fullPage: true });
    await phone.pressSequentially('11955550001');
    // O envio pela Meta não existe aqui: a resposta é a do servidor quando ela aceita (WhatsAppNewsInviteTest).
    await page.route('**/novidades/codigo', (route) => route.fulfill({ json: { masked: '+55 11 •••••-0001', resend_in: 60 } }));
    await page.getByRole('button', { name: 'Enviar código' }).click();
    await expect(page.getByLabel('Código de 6 dígitos')).toBeVisible();
    expect(await sideways(page)).toBe(0);
    if (process.env.FOTOS) await page.screenshot({ path: `${process.env.FOTOS}/assinou-codigo-390.png`, fullPage: true });
    await page.setViewportSize({ width: 1280, height: 900 });
    if (process.env.FOTOS) await page.screenshot({ path: `${process.env.FOTOS}/assinou-codigo.png`, fullPage: true });
});

test('no Superadmin, a lista de quem aceitou e o botão de saída no modelo novo', async ({ visit }) => {
    const page = await visit(DESKTOP);
    const { stdout } = await promisify(execFile)(php, ['tests/Browser/superadmin.php', 'membro'], { cwd: root, env });
    const member = JSON.parse(stdout) as { email: string; code: string };
    await page.goto('/login');
    await page.getByLabel(/^E-mail/).fill(member.email);
    await page.getByLabel(/^Senha/).fill('senha-de-teste');
    await page.keyboard.press('Enter');
    await page.getByRole('textbox', { name: /Código/ }).first().fill(member.code);
    await page.getByRole('button', { name: 'Próxima' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.goto('/superadmin/whatsapp?tab=marketing');
    await expect(page.getByRole('heading', { name: 'Quem aceitou' })).toBeVisible();
    if (process.env.FOTOS) await page.screenshot({ path: `${process.env.FOTOS}/superadmin.png`, fullPage: true });
    await page.goto('/superadmin/whatsapp?tab=templates');
    await page.getByRole('button', { name: 'Novo modelo', exact: true }).first().click();
    await page.getByRole('radio', { name: /^Marketing/ }).click();
    await expect(page.getByLabel('Prévia da mensagem no WhatsApp').getByText('Não quero receber')).toBeVisible();
    if (process.env.FOTOS) await page.screenshot({ path: `${process.env.FOTOS}/superadmin-modelo.png` });
});
