import React from 'react';
import { createNativeStackNavigator } from '@react-navigation/native-stack';
import type { BmgStackParamList } from '../../navigation/types';
import { useNativeStackMotionOptions } from '../../navigation/useNativeStackMotionOptions';
import { BmgUnitsScreen } from './screens/BmgUnitsScreen';
import { BmgUnitDetailScreen } from './screens/BmgUnitDetailScreen';

const Stack = createNativeStackNavigator<BmgStackParamList>();

export function BmgStack() {
  const motion = useNativeStackMotionOptions();
  return (
    <Stack.Navigator screenOptions={motion}>
      <Stack.Screen name="BmgUnits" component={BmgUnitsScreen} />
      <Stack.Screen name="BmgUnitDetail" component={BmgUnitDetailScreen} />
    </Stack.Navigator>
  );
}
