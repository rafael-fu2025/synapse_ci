import { ApiError, authorizedFetch, bindApiClient, request, type ApiBinding } from '../client';
import type { ProfileCardLogoMeta } from '../types';

export type ProfileCardLogoAsset =
  | { kind: 'svg'; xml: string; width: number; height: number }
  | { kind: 'raster'; uri: string; width: number; height: number };

const DEFAULT_WIDTH = 638;
const DEFAULT_HEIGHT = 529;

export function isProfileCardLogoAsset(value: unknown): value is ProfileCardLogoAsset {
  if (!value || typeof value !== 'object') {
    return false;
  }
  const candidate = value as Record<string, unknown>;
  if (typeof candidate.width !== 'number' || typeof candidate.height !== 'number'
      || candidate.width <= 0 || candidate.height <= 0) {
    return false;
  }
  if (candidate.kind === 'svg') {
    return typeof candidate.xml === 'string' && candidate.xml.includes('<svg');
  }
  if (candidate.kind === 'raster') {
    return typeof candidate.uri === 'string' && candidate.uri.startsWith('data:image/');
  }
  return false;
}

export function profileCardLogoMeta(binding?: ApiBinding): Promise<{ data: ProfileCardLogoMeta }> {
  return (binding ? bindApiClient(binding).request : request)<{ data: ProfileCardLogoMeta }>(
    'api/v1/branding/profile-card-logo/meta',
  );
}

/**
 * Fetches the active tenant's dynamic profile card logo over the authenticated API.
 * Returns sanitized SVG markup or a credential-free raster data URI so bearer tokens
 * never leak into native image caches.
 */
export async function profileCardLogoAsset(
  meta: Pick<ProfileCardLogoMeta, 'width' | 'height'> | null | undefined,
  binding?: ApiBinding,
): Promise<ProfileCardLogoAsset | null> {
  const client = bindApiClient(binding);
  const width = meta && meta.width > 0 ? meta.width : DEFAULT_WIDTH;
  const height = meta && meta.height > 0 ? meta.height : DEFAULT_HEIGHT;

  return client.run(async signal => {
    const response = await authorizedFetch('api/v1/branding/profile-card-logo', { method: 'GET' }, client);
    client.assertCurrent();
    if (!response.ok) {
      throw new ApiError(response.status, {
        code: 'branding_logo_unavailable',
        message: 'The profile card logo could not be loaded.',
      });
    }

    const contentType = response.headers.get('Content-Type')?.split(';')[0].trim().toLowerCase();
    if (contentType === 'image/svg+xml') {
      const xml = await response.text();
      client.assertCurrent();
      if (!xml.includes('<svg')) {
        return null;
      }
      return { kind: 'svg', xml, width, height };
    }

    if (contentType !== 'image/png' && contentType !== 'image/webp' && contentType !== 'image/jpeg') {
      throw new Error('The server returned an unsupported profile card logo format.');
    }

    const blob = await response.blob();
    client.assertCurrent();
    const uri = await new Promise<string>((resolve, reject) => {
      const reader = new FileReader();
      const abort = () => {
        try { reader.abort(); }
        catch { /* Native reader may have already completed. */ }
        finish(new Error('The profile card logo could not be read.'));
      };
      const finish = (error?: unknown) => {
        signal.removeEventListener('abort', abort);
        try {
          client.assertCurrent();
          if (error) { reject(error); }
          else if (typeof reader.result === 'string') { resolve(reader.result); }
          else { reject(new Error('The profile card logo could not be read.')); }
        } catch (failure) { reject(failure); }
      };
      reader.onload = () => finish();
      reader.onerror = reader.onabort = () => finish(new Error('The profile card logo could not be read.'));
      signal.addEventListener('abort', abort, { once: true });
      if (signal.aborted) { abort(); return; }
      try { reader.readAsDataURL(blob); }
      catch (error) { finish(error); }
    });

    return { kind: 'raster', uri, width, height };
  });
}
