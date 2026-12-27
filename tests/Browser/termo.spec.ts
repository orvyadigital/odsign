import { DESKTOP, PHONE, agree, expect, sendEnvelope, signButton, test } from './support';
import { sideways } from './telas';

for (const [screen, name] of [[PHONE, '390'], [DESKTOP, '1280']] as const)
    test(`${name}: Assinar só libera com a caixa do termo e da Política marcada`, async ({ visit }) => {
        const [link] = await sendEnvelope({ people: [{ email: 'termo@example.com' }, {}] });
        const page = await visit(screen);
        await page.goto(link);
        const box = page.getByRole('checkbox', { name: /^Li e aceito o termo de uso de assinatura eletrônica e a Política de privacidade/ });
        await expect(box).toHaveCount(1);
        await expect(box).not.toBeChecked();
        // Com o documento já aberto: é a caixa que segura o botão, e não o carregamento.
        await expect(signButton(page)).not.toHaveAttribute('aria-busy', 'true');
        await expect(signButton(page)).toBeDisabled();
        if (name === '1280') await expect(page.getByRole('banner').getByRole('button', { name: 'Assinar' })).toBeDisabled();
        expect(await sideways(page)).toBe(0);
        if (process.env.FOTOS) await page.screenshot({ path: `${process.env.FOTOS}/termo-${name}.png` });

        // O link do termo abre a janela sem marcar a caixa.
        await page.getByRole('button', { name: /^termo de uso/ }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Fechar' }).last().click();
        await expect(box).not.toBeChecked();

        await box.check();
        await expect(signButton(page)).toBeEnabled();
        if (process.env.FOTOS) await page.screenshot({ path: `${process.env.FOTOS}/termo-marcado-${name}.png` });
        await box.uncheck();
        await expect(signButton(page)).toBeDisabled();
        await box.check();
        await signButton(page).click();
        await expect(page.getByRole('dialog').getByRole('button', { name: 'Confirmar e assinar' })).toBeVisible();
        // Aceito uma vez, a caixa não volta.
        await page.reload();
        await expect(signButton(page)).toBeEnabled();
        await expect(box).toHaveCount(0);
    });

test('documentos pedidos e assinatura no campo: sem a caixa, a página leva até ela', async ({ visit }) => {
    const [link] = await sendEnvelope({ people: [{ attachment_requests: [{ name: 'Comprovante de residência' }] }] });
    const page = await visit(PHONE);
    await page.goto(link);
    const box = page.getByRole('checkbox', { name: /^Li e aceito o termo/ });
    await page.getByRole('button', { name: 'Enviar agora' }).click();
    await expect(page.getByText('Antes de continuar, marque que você aceita o termo')).toBeVisible();
    await expect(box).toBeFocused();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await agree(page);
    await page.getByRole('button', { name: 'Enviar agora' }).click();
    await expect(page.getByRole('dialog')).toBeVisible();

    const [other] = await sendEnvelope({ people: [{}, {}], fields: [{ type: 'signature', page: 1, x: 60, y: 460, width: 200, height: 40, required: true }] });
    await page.goto(other);
    await page.locator('[data-field-id]').getByRole('button').click();
    await expect(box).toBeFocused();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await agree(page);
    await page.locator('[data-field-id]').getByRole('button').click();
    await expect(page.getByRole('dialog').getByRole('button', { name: /Adotar/ })).toBeVisible();
});
