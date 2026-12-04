import React from 'react';
import { createBottomTabNavigator } from '@react-navigation/bottom-tabs';
import { CalendarDays, ClipboardList, Cog, ListTodo, MessageCircle } from 'lucide-react-native';
import { BmgStack } from '../features/bmg/BmgStack';
import { TeamChatRoot } from '../features/team-chat';
import { TeamCalendarRoot } from '../features/team-calendar/TeamCalendarStack';
import { CombinedTasksStack, MyTasksStack, TeamBoardStack } from '../features/team-tasks/TeamTaskStacks';
import { WorkspaceTabsParamList } from './types';
import { ContextTabBarBinding } from './ContextTabBarBinding';
import { usePeerTabMotionOptions } from './useTabMotionOptions';
import { useWorkspace } from '../features/workspace/WorkspaceContext';

const Tab = createBottomTabNavigator<WorkspaceTabsParamList>();
const ICONS = {
  BmgOperations: Cog,
  TeamBoard: ClipboardList,
  MyTasks: ListTodo,
  TeamChat: MessageCircle,
  TeamCalendar: CalendarDays,
} as const;
const LABELS = {
  BmgOperations: 'BMG',
  TeamBoard: 'Team Board',
  MyTasks: 'My Tasks',
  TeamChat: 'Team Chat',
  TeamCalendar: 'Team Calendar',
} as const;

export function WorkspaceTabs() {
  const motion = usePeerTabMotionOptions();
  const { activeUnit, workEnabled } = useWorkspace();
  const enabled = activeUnit?.features;
  const bmgEnabled = activeUnit?.unit === 'facilities' && enabled?.bmg_operations === true;
  const combineTasks = bmgEnabled && enabled?.team_board !== false;
  if (workEnabled === false) { return null; }
  return (
    <Tab.Navigator
      key={activeUnit?.unit ?? 'no-unit'}
      tabBar={(props) => <ContextTabBarBinding mode="workspace" {...props} />}
      screenOptions={({ route }) => ({
        ...motion,
        tabBarStyle: { height: 0 },
        tabBarLabel: combineTasks && route.name === 'TeamBoard' ? 'Tasks' : LABELS[route.name],
        tabBarIcon: ({ color, focused }) => {
          const Icon = ICONS[route.name];
          return <Icon size={21} color={color} strokeWidth={focused ? 2.5 : 2} />;
        },
      })}>
      {bmgEnabled ? <Tab.Screen name="BmgOperations" component={BmgStack} /> : null}
      {enabled?.team_board !== false ? (
        <Tab.Screen name="TeamBoard" component={combineTasks ? CombinedTasksStack : TeamBoardStack} />
      ) : null}
      {!combineTasks && enabled?.my_tasks !== false ? <Tab.Screen name="MyTasks" component={MyTasksStack} /> : null}
      {enabled?.team_chat !== false ? <Tab.Screen name="TeamChat" component={TeamChatRoot} /> : null}
      {enabled?.team_calendar !== false ? <Tab.Screen name="TeamCalendar" component={TeamCalendarRoot} /> : null}
    </Tab.Navigator>
  );
}
