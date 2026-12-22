/** Dated things from the Us overview that the Ours calendar would otherwise miss. */
type Todo = { title: string; due: string }
type Goal = { title: string; owner: string | null; is_you: boolean; deadline: string | null; percent: number | null }
export type UsOverviewDates = { state?: string; list?: Todo[]; goals?: Goal[] }
export type SharedEvent = {
  id: string; boardId: string; boardName: string; columnName: string; title: string; date: string
  time: string; completed: boolean; color: string; source: 'todo' | 'goal'; target: 'todo' | 'goals' | 'dashboard'
}

export const SHARED_CALENDAR_ID = '__shared_with_partner__'
const SHARED_COLOR = '#b69ce0'
const COMPLETE_PERCENT = 100

export function sharedEvents(us: UsOverviewDates, t: (key: string) => string): SharedEvent[] {
  const base = { boardId: SHARED_CALENDAR_ID, boardName: t('Shared with your partner'), time: '', color: SHARED_COLOR }
  const todos = (us.list ?? []).flatMap((todo, index): SharedEvent[] => todo.due ? [{
    ...base, id: `todo-${index}`, source: 'todo', target: 'todo', title: todo.title, date: todo.due,
    columnName: t('Shared list'), completed: false,
  }] : [])
  const goals = (us.goals ?? []).flatMap((goal, index): SharedEvent[] => goal.deadline ? [{
    ...base, id: `goal-${index}`, source: 'goal', title: goal.title, date: goal.deadline,
    // A partner's own goal is only visible on the overview; Ours and your own goals have a page to open.
    target: goal.owner === null || goal.is_you ? 'goals' : 'dashboard',
    columnName: goal.owner ?? t('Ours'), completed: (goal.percent ?? 0) >= COMPLETE_PERCENT,
  }] : [])
  return [...todos, ...goals]
}
