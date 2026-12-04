import { useQuery } from '@tanstack/react-query';
import { useApiClient } from '../../api/runtime';
import {
  isProfileCardLogoAsset,
  profileCardLogoAsset,
  type ProfileCardLogoAsset,
} from '../../api/endpoints/branding';
import { queryKeys } from '../../api/queryKeys';
import type { ProfileCardLogoMeta } from '../../api/types';
import { useAuth } from '../../store/auth';

/**
 * Loads the tenant's custom yearly profile card logo when configured by a superadmin.
 * Skips the network request when the built-in default logo is active, so ProfileCard
 * renders the bundled LEVIN7_ART immediately.
 */
export function useProfileCardLogo(
  meta: ProfileCardLogoMeta | null | undefined,
): ProfileCardLogoAsset | null {
  const apiClient = useApiClient();
  const { user } = useAuth();
  const tenantId = user?.tenant_id ?? 0;
  const version = meta?.version ?? 'default';
  const shouldFetch = Boolean(
    user !== null && tenantId > 0 && meta && !meta.is_default && version !== 'default',
  );

  const query = useQuery({
    queryKey: queryKeys.profileCardLogo(tenantId, version),
    queryFn: () => profileCardLogoAsset(meta, apiClient),
    enabled: shouldFetch,
    staleTime: 300_000,
  });

  if (!shouldFetch) {
    return null;
  }

  return isProfileCardLogoAsset(query.data) ? query.data : null;
}
