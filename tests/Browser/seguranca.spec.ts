import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { env, php, root } from './env.mjs';
import { DESKTOP, PHONE, expect, login, newAccount, test } from './support';

/** "Confirme que é você" antes de uma ação sensível. O 423 do servidor deixa um aviso no console. */
const later = (email: string) => promisify(execFile)(php, ['tests/Browser/app.php', 'unconfirm', email], { cwd: root, env });

test.describe('confirmação', () => {
    test.use({ expectedErrors: /status of 4(23|22)/ });

    for (const [name, device] of Object.entries({ computador: DESKTOP, celular: PHONE })) {
        test(`o token novo pede a senha, e o pedido segue sozinho depois dela (${name})`, async ({ visit }) => {
            const { email } = await newAccount();
            const page = await visit(device);
            await login(page, email);
            await later(email);
            await page.goto('/configuracoes/api');
            await page.getByRole('button', { name: 'Novo token' }).first().click();
            await page.getByRole('dialog').getByRole('textbox').first().fill('ERP');
            await page.getByRole('dialog').getByRole('button', { name: /Criar|Gerar/ }).click();

            const dialog = page.getByRole('dialog', { name: 'Confirme que é você' });
            await expect(dialog).toBeVisible();
            const password = dialog.getByLabel(/^Senha/);
            await expect(password).toBeFocused();
            await password.fill('errada');
            await page.keyboard.press('Enter');
            await expect(dialog).toContainText(/incorreta/i);
            await password.fill('senha-de-teste');
            await dialog.getByRole('button', { name: 'Confirmar' }).click();
            await expect(dialog).toBeHidden();
            await expect(page.getByText('ERP', { exact: true }).first()).toBeAttached();
        });
    }

    test('sem a senha, o código vai por e-mail; cancelar não faz nada', async ({ visit }) => {
        const { email } = await newAccount();
        const page = await visit(PHONE);
        await login(page, email);
        await later(email);
        await page.goto('/configuracoes/api');
        await page.getByRole('button', { name: 'Novo token' }).first().click();
        await page.getByRole('dialog').getByRole('textbox').first().fill('ERP');
        await page.getByRole('dialog').getByRole('button', { name: /Criar|Gerar/ }).click();
        const dialog = page.getByRole('dialog', { name: 'Confirme que é você' });
        await dialog.getByRole('button', { name: 'Receber um código por e-mail' }).click();
        await expect(dialog).toContainText(`Enviamos um código para ${email}.`);
        await expect(dialog.getByLabel(/^Código/)).toBeVisible();
        await dialog.getByRole('button', { name: 'Cancelar' }).click();
        await expect(dialog).toBeHidden();
        await page.goto('/configuracoes/api');
        await expect(page.getByText('ERP', { exact: true })).toHaveCount(0);
    });
});
