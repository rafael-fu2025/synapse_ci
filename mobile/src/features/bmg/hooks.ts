import { useQuery, useQueryClient, type RefetchOptions } from '@tanstack/react-query';
import { ApiError, NetworkError } from '../../api/client';
import * as bmgApi from '../../api/endpoints/bmg';
import { queryKeys } from '../../api/queryKeys';
import { useApiClient, useApiMutation } from '../../api/runtime';
import { useActiveScreen } from '../../lib/useActiveScreen';
import { useAuth } from '../../store/auth';

const UNITS_POLL_MS = 15_000;
const UNIT_DETAIL_POLL_MS = 10_000;

function useIdentity(): { tenantId: number; userId: number } {
  const { user } = useAuth();
  return { tenantId: user?.tenant_id ?? 0, userId: user?.id ?? 0 };
}

export function bmgErrorMessage(error: unknown, fallback = 'Could not complete the BMG request.'): string {
  if (error instanceof ApiError) {
    if (error.status === 409) {
      return error.message || 'Drum state changed. Refresh and try again.';
    }
    if (error.status === 403) {
      return error.message || 'You do not have permission for this BMG action.';
    }
    return error.message || fallback;
  }
  if (error instanceof NetworkError) {
    return 'Cannot reach the server. Check your connection and try again.';
  }
  return error instanceof Error && error.message ? error.message : fallback;
}

export function useBmgUnits() {
  const apiClient = useApiClient();
  const { tenantId, userId } = useIdentity();
  const active = useActiveScreen(tenantId > 0 && userId > 0);
  const query = useQuery({
    queryKey: queryKeys.bmgUnits(tenantId, userId),
    queryFn: () => bmgApi.listBmgUnits(apiClient),
    enabled: active,
    refetchInterval: active ? UNITS_POLL_MS : false,
    staleTime: 5_000,
  });
  return {
    ...query,
    eligible: active,
    refetch: (options?: RefetchOptions) => (active && apiClient.isCurrent() ? query.refetch(options) : Promise.resolve(query)),
  };
}

export function useBmgUnit(unitId: number) {
  const apiClient = useApiClient();
  const { tenantId, userId } = useIdentity();
  const active = useActiveScreen(tenantId > 0 && userId > 0 && unitId > 0);
  const query = useQuery({
    queryKey: queryKeys.bmgUnit(tenantId, userId, unitId),
    queryFn: () => bmgApi.getBmgUnit(unitId, apiClient),
    enabled: active,
    refetchInterval: active ? UNIT_DETAIL_POLL_MS : false,
    staleTime: 3_000,
  });
  return {
    ...query,
    eligible: active,
    refetch: (options?: RefetchOptions) => (active && apiClient.isCurrent() ? query.refetch(options) : Promise.resolve(query)),
  };
}

export function useSendBmgCommand(unitId: number) {
  const queryClient = useQueryClient();
  const { tenantId, userId } = useIdentity();
  return useApiMutation({
    mutationFn: (payload: bmgApi.BmgCommandPayload, client) => bmgApi.sendBmgCommand(unitId, payload, client),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: queryKeys.bmgRoot(tenantId, userId) }).catch(() => undefined);
    },
  });
}

export function useSaveBmgSchedule(unitId: number) {
  const queryClient = useQueryClient();
  const { tenantId, userId } = useIdentity();
  return useApiMutation({
    mutationFn: (payload: bmgApi.BmgSchedulePayload, client) => bmgApi.saveBmgSchedule(unitId, payload, client),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: queryKeys.bmgRoot(tenantId, userId) }).catch(() => undefined);
    },
  });
}

export function useStartBmgBatch(unitId: number) {
  const queryClient = useQueryClient();
  const { tenantId, userId } = useIdentity();
  return useApiMutation({
    mutationFn: (payload: bmgApi.BmgStartBatchPayload, client) => bmgApi.startBmgBatch(unitId, payload, client),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: queryKeys.bmgRoot(tenantId, userId) }).catch(() => undefined);
    },
  });
}

export function useReleaseBmgBatch() {
  const queryClient = useQueryClient();
  const { tenantId, userId } = useIdentity();
  return useApiMutation({
    mutationFn: (input: { batchId: number; payload: bmgApi.BmgReleaseBatchPayload }, client) =>
      bmgApi.releaseBmgBatch(input.batchId, input.payload, client),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: queryKeys.bmgRoot(tenantId, userId) }).catch(() => undefined);
    },
  });
}

export function useCancelBmgBatch() {
  const queryClient = useQueryClient();
  const { tenantId, userId } = useIdentity();
  return useApiMutation({
    mutationFn: (input: { batchId: number; payload: bmgApi.BmgCancelBatchPayload }, client) =>
      bmgApi.cancelBmgBatch(input.batchId, input.payload, client),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: queryKeys.bmgRoot(tenantId, userId) }).catch(() => undefined);
    },
  });
}
