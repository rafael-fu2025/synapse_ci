import { useQuery, useQueryClient } from '@tanstack/react-query';
import { bindApiQueryResult, useApiClient, useApiMutation } from '../../api/runtime';
import * as guidanceApi from '../../api/endpoints/guidance';
import { queryKeys } from '../../api/queryKeys';

export function useGuidanceDashboard(enabled = true) {
  const apiClient = useApiClient();
  return bindApiQueryResult(apiClient, useQuery({
    queryKey: queryKeys.guidanceDashboard,
    queryFn: () => guidanceApi.dashboard(apiClient),
    enabled,
  }));
}

export function useAcknowledgeCallSlip() {
  const client = useQueryClient();
  return useApiMutation({
    mutationFn: (id: number, apiClient) => guidanceApi.acknowledgeCallSlip(id, apiClient),
    onSuccess: () => {
      client.invalidateQueries({ queryKey: queryKeys.guidanceDashboard }).catch(() => undefined);
      client.invalidateQueries({ queryKey: queryKeys.notifications }).catch(() => undefined);
    },
  });
}
