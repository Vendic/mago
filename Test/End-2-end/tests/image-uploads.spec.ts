/*
 * Copyright © Mago Assistant
 */

import path from 'node:path';
import {expect, type Page, test} from '@playwright/test';
import ChatPanel from 'Pages/backend/ChatPanel';
import ChatMock from 'Actions/backend/ChatMock';
import {lookupProduct} from 'Fixtures/scenarios';

const chatPanel = new ChatPanel();
const chatMock = new ChatMock();

const MAGENTO_LOGO = path.resolve(__dirname, '../fixtures/magento-logo.png');

/**
 * Image attachments let the administrator attach screenshots or product images to a message
 * before sending. Requires `mago/chat/image_uploads` set to 1.
 */
const fileInput = (page: Page) => page.locator('#mago-image-input');
const previewList = (page: Page) => page.locator('#mago-attachments-preview');
const previewChips = (page: Page) => page.locator('#mago-attachments-preview .mago-attachment-chip');
const imagePrivacyHint = (page: Page) => page.locator('#mago-image-privacy-hint');
const dangerCallout = (page: Page) => page.locator('#mago-messages .mago-callout.is-danger');

async function openWithMock(page: Page) {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);
}

test.describe('Image uploads', () => {
  test('it stages the Magento logo with a preview chip and privacy hint without auto-sending', async ({page}) => {
    const streamRequests = chatMock.countRequestsTo(page, /\/mago\/chat\/stream/);
    await openWithMock(page);

    await fileInput(page).setInputFiles(MAGENTO_LOGO);

    await expect(previewList(page)).toBeVisible();
    await expect(previewChips(page)).toHaveCount(1);
    await expect(previewChips(page).first()).toContainText('magento-logo.png');
    await expect(imagePrivacyHint(page)).toBeVisible();
    await expect(chatPanel.sendButton(page)).not.toHaveClass(/\bis-idle\b/);
    expect(streamRequests.total()).toBe(0);
  });

  test('it sends the attached Magento logo in the stream payload and renders a collapsible pill in the bubble', async ({page}) => {
    let postedPayload: Record<string, unknown> | null = null;
    await openWithMock(page);

    page.on('request', (request) => {
      if (/\/mago\/chat\/stream/.test(request.url()) && request.method() === 'POST') {
        postedPayload = request.postDataJSON() as Record<string, unknown>;
      }
    });

    await fileInput(page).setInputFiles(MAGENTO_LOGO);
    await expect(previewChips(page)).toHaveCount(1);

    await chatPanel.askAndAwaitReply(page, 'What logo is this?');

    expect(postedPayload).not.toBeNull();
    const attachments = (postedPayload as Record<string, unknown>).attachments as Array<Record<string, unknown>>;
    expect(Array.isArray(attachments)).toBe(true);
    expect(attachments).toHaveLength(1);
    expect(attachments[0].name).toBe('magento-logo.png');
    expect(attachments[0].mime_type).toBe('image/png');
    expect(String(attachments[0].data_url)).toMatch(/^data:image\/png;base64,[A-Za-z0-9+/=]+$/);

    await expect(previewList(page)).toBeHidden();
    await expect(imagePrivacyHint(page)).toBeHidden();

    const userBubble = chatPanel.userMessages(page).first();
    const toggle = userBubble.locator('details.mago-msg-attachments-toggle');
    const summary = toggle.locator('summary.mago-msg-attachments-summary');
    const img = toggle.locator('img.mago-msg-attachment-img');

    await expect(summary).toContainText(/1 image attached \(.*, image\/png\)/);
    await expect(img).toBeHidden();

    await summary.click();
    await expect(img).toBeVisible();
    await expect(img).toHaveAttribute('alt', 'magento-logo.png');
  });

  test('it shows Mago\'s native danger callout for unsupported file types', async ({page}) => {
    await openWithMock(page);

    await fileInput(page).setInputFiles({
      name: 'malicious.svg',
      mimeType: 'image/svg+xml',
      buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>'),
    });

    await expect(previewChips(page)).toHaveCount(0);
    await expect(dangerCallout(page)).toBeVisible();
    await expect(dangerCallout(page)).toContainText('Unsupported image type');
  });

  test('it clears staged images when starting a new chat', async ({page}) => {
    await openWithMock(page);

    await fileInput(page).setInputFiles(MAGENTO_LOGO);
    await expect(previewChips(page)).toHaveCount(1);
    await expect(imagePrivacyHint(page)).toBeVisible();

    await page.locator('#mago-new').click();

    await expect(previewChips(page)).toHaveCount(0);
    await expect(previewList(page)).toBeHidden();
    await expect(imagePrivacyHint(page)).toBeHidden();
  });
});
