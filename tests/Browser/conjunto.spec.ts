import type { Page } from '@playwright/test';
import { DESKTOP, PHONE, agree, expect, signButton, test } from './support';
import { enter, newEnvelope, newOwner, sendSet, sideways } from './telas';

/** Um PDF assinado para cada documento: um envio, um convite, uma confirmação e um envelope por documento. */
const TERMS = ['Termo de Recursos Humanos', 'Termo de Vendas e atendimento ao cliente', 'Termo de Tecnologia da Informação'];
const owner = () => newOwner({ features: ['envelope_sets'] });
const photo = async (page: Page, name: string) => {
    if (process.env.FOTOS) await page.screenshot({ path: `${process.env.FOTOS}/conjunto-${name}.png`, fullPage: true });
};
const item = (page: Page, name: string) => page.getByRole('listitem').filter({ hasText: name });

for (const [screen, width] of [[PHONE, '390'], [DESKTOP, '1280']] as const) {
    test(`${width}: quem envia liga a opção e acompanha os documentos do mesmo envio`, async ({ visit }) => {
        const me = await owner();
        const page = await visit(screen);
        await enter(page, me, `${await newEnvelope(me, { subject: 'Termos por setor', documents: TERMS })}/preparar`);
        const option = page.getByRole('switch', { name: /^Um PDF assinado para cada documento/ });
        await expect(option).not.toBeChecked();
        await option.click();
        await expect(page.getByText('Serão enviados 3 envelopes, com um só convite')).toBeVisible();
        expect(await sideways(page)).toBe(0);
        await photo(page, `preparar-${width}`);
        await page.getByRole('button', { name: 'Enviar para assinatura' }).click();

        await expect(page).toHaveURL(/conjunto=/);
        for (const name of TERMS) await expect(page.getByRole('link', { name }).first()).toBeVisible();
        expect(await sideways(page)).toBe(0);
        await photo(page, `lista-${width}`);
        await page.getByRole('link', { name: TERMS[1] }).first().click();
        await expect(page.getByRole('heading', { name: 'Do mesmo envio' })).toBeVisible();
        await expect(page.getByRole('link', { name: TERMS[2] })).toBeVisible();
        expect(await sideways(page)).toBe(0);
        await photo(page, `envelope-${width}`);
    });

    test(`${width}: a pessoa confirma uma vez e cada documento fica com o próprio arquivo`, async ({ visit }) => {
        const [link] = await sendSet(await owner(), TERMS, { subject: 'Termos por setor' });
        const page = await visit(screen);
        await page.goto(link);
        await expect(signButton(page)).toHaveText('Assinar 3 documentos');
        await expect(signButton(page)).toBeDisabled();
        expect(await sideways(page)).toBe(0);
        await photo(page, `assinar-${width}`);
        await agree(page);
        await signButton(page).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Confirmar e assinar' }).click();
        await expect(page.getByText('Documentos concluídos')).toBeVisible();
        for (const name of TERMS) {
            await expect(item(page, name).getByText('Concluído')).toBeVisible();
            const file = await page.request.get((await item(page, name).getByRole('link').getAttribute('href'))!);
            expect(file.headers()['content-type']).toContain('application/pdf');
        }
        expect(await sideways(page)).toBe(0);
        await photo(page, `fim-${width}`);
    });
}

test('recusa um documento e assina os outros, sem o aviso de documento corrigido', async ({ visit }) => {
    const [link] = await sendSet(await owner(), TERMS);
    const page = await visit(PHONE);
    await page.goto(link);
    await page.getByRole('button', { name: 'Outras ações' }).click();
    await page.getByRole('menuitem', { name: /^Recusar/ }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByRole('textbox').fill('Não trabalho com vendas.');
    const refuse = dialog.getByRole('button', { name: 'Recusar' });
    await expect(refuse).toBeDisabled();
    await dialog.getByRole('checkbox', { name: TERMS[1] }).check();
    await photo(page, 'recusar-390');
    await refuse.click();

    await expect(signButton(page)).toHaveText('Assinar 2 documentos');
    await expect(item(page, TERMS[1]).getByText('Recusado')).toBeVisible();
    await expect(page.getByText('Os documentos mudaram')).toHaveCount(0);
    await photo(page, 'recusado-390');
    await agree(page);
    await signButton(page).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Confirmar e assinar' }).click();
    await expect(page.getByText('Documentos concluídos')).toBeVisible();
    await expect(item(page, TERMS[1]).getByText('Recusado')).toBeVisible();
    await expect(item(page, TERMS[0]).getByText('Concluído')).toBeVisible();
});

test('com a ordem de assinatura ou um documento só, Preparar explica', async ({ visit }) => {
    const me = await owner();
    const page = await visit(DESKTOP);
    await enter(page, me, `${await newEnvelope(me)}/preparar`);
    await expect(page.getByRole('button', { name: 'Enviar para assinatura' })).toBeVisible();
    await expect(page.getByText('Um PDF assinado para cada documento')).toHaveCount(0);

    await page.goto(`${await newEnvelope(me, { documents: TERMS, people: [{}, { name: 'Beto Dois', email: 'beto@example.com' }] })}/preparar`);
    await page.getByRole('switch', { name: /^Um PDF assinado para cada documento/ }).click();
    await page.getByRole('checkbox', { name: 'Definir a ordem de assinatura' }).check();
    await expect(page.getByText('Esta opção não funciona com a ordem de assinatura. Desligue uma das duas.')).toBeVisible();
});
