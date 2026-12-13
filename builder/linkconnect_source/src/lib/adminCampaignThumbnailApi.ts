import type { AdminCampaign, AiImageGeneratePayload } from './api';
import { adminApiPost, adminApiPostFormData } from './api';

export function uploadAdminCampaignThumbnail(cpId: number, file: File) {
  const form = new FormData();
  form.append('action', 'upload');
  form.append('file', file);
  return adminApiPostFormData<{
    message: string;
    thumbnailUrl?: string;
    campaign: AdminCampaign | null;
  }>(`campaign-thumbnail.php?cpId=${cpId}`, form);
}

export function generateAdminCampaignThumbnailAi(
  payload: { cpId: number } & AiImageGeneratePayload,
) {
  return adminApiPost<{
    message: string;
    thumbnailUrl?: string;
    campaign: AdminCampaign | null;
    prompt?: string;
  }>('ai.php', { action: 'generate_thumbnail', ...payload });
}