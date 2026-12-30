<?php

// To add a language, copy this file (for example to de_DE.inc) and translate
// the texts on the right. Keep $n, $date, $days, $rule and $sender. Missing texts stay in English.

$labels = [];
$labels['title'] = 'AI Inbox';
$labels['version'] = 'Plugin version';
$labels['resize'] = 'Resize AI Inbox';

$labels['overdue'] = 'Overdue';
$labels['today'] = 'Today';
$labels['tomorrow'] = 'Tomorrow';
$labels['this_week'] = 'This Week';
$labels['other'] = 'Other';
$labels['snoozed'] = 'Snoozed';

$labels['due'] = 'Due $date';
$labels['done'] = 'Done';
$labels['dismiss'] = 'Dismiss';
$labels['undo'] = 'Undo';
$labels['snooze'] = 'Snooze';
$labels['inaweek'] = 'In a week';
$labels['snoozedate'] = 'Snooze until';
$labels['setdate'] = 'Set date';
$labels['snoozeduntil'] = 'Snoozed until $date';
$labels['showmore'] = 'Show $n more';
$labels['showsnoozed'] = 'Show $n snoozed';

$labels['highpriority'] = 'High priority';

// Emails the LLM was unsure about, and those it skipped
$labels['showreview'] = 'Needs review ($n)';
$labels['showskipped'] = 'Skipped emails ($n)';
$labels['clearlist'] = 'Clear list';
$labels['notecleared'] = 'Skipped emails cleared';
$labels['track'] = 'Track';
$labels['skip'] = 'Skip';
$labels['skipsimilar'] = 'Skip similar emails';
$labels['alwayssender'] = 'Always track this sender';
$labels['neversender'] = 'Never track this sender';
$labels['trackhint'] = 'Add it to your items, and teach the LLM to track similar emails';
$labels['skiphint'] = 'Leave it out, and teach the LLM to skip similar emails';
$labels['dismisshint'] = 'Only remove it from this list. The LLM learns nothing from it.';
$labels['notetrack'] = 'Added to your items. The LLM will learn from this.';
$labels['noteskip'] = 'Skipped. The LLM will learn from this.';
$labels['notedismiss'] = 'Dismissed. The LLM learns nothing from this.';
$labels['noteunlike'] = 'Similar emails will be more likely to be skipped';
$labels['notealways'] = 'Always tracking $sender';
$labels['notenever'] = 'Never tracking $sender';

$labels['justnow'] = 'just now';
$labels['minutesago'] = '$nm ago';
$labels['hoursago'] = '$nh ago';
$labels['daysago'] = '$nd ago';

// Toolbar button and its window
$labels['emailbutton'] = 'Track or skip emails like this one';
$labels['historylisted'] = 'This email is on your list.';
$labels['historydone'] = 'This email was on your list and is done.';
$labels['historytrack'] = 'Tracked';
$labels['historyskip'] = 'Skipped';
$labels['historyreview'] = 'Needs review';
$labels['historychecked'] = 'Checked, but no decision was saved';
$labels['historyyoutrack'] = 'You chose to track this email.';
$labels['historyyouskip'] = 'You chose to skip this email.';
$labels['historydismissed'] = 'It needed review, and you dismissed it.';
$labels['historynone'] = 'Not checked. It may be too new, or from before this folder was watched.';
$labels['historyunwatched'] = 'Not checked, because this folder is not watched.';
$labels['forgetchoice'] = 'Forget my choice';
$labels['watchfolder'] = 'Watch this folder';
$labels['matchesalways'] = 'Matches your Always track rule: $rule';
$labels['matchesnever'] = 'Matches your Never track rule: $rule';
$labels['removerule'] = 'Remove rule';
$labels['choicelegend'] = 'This email and similar ones';
$labels['choicetrack'] = 'Track';
$labels['choiceskip'] = 'Skip';
$labels['similarlegend'] = 'What is similar?';
$labels['similarllm'] = 'Let the LLM judge';
$labels['similarwords'] = 'Always if from $sender with this in the subject:';
$labels['similarwordslabel'] = 'Text in the subject';
$labels['similarsender'] = 'Always if from $sender';
$labels['rulecount'] = 'Matches $n of the emails checked in the last $days days';

// Settings > Preferences > AI Inbox
$labels['watchedfolders'] = 'Folders to watch';
$labels['foldershelp'] = 'Emails in other folders are never checked. If a filter moves emails to a folder, select that folder too.';
$labels['whattotrack'] = 'What to track';
$labels['alerts'] = 'Monitoring alerts';
$labels['alertsall'] = 'All';
$labels['alertswarning'] = 'Warning and above';
$labels['alertscritical'] = 'Critical only';
$labels['alertsnone'] = 'None';
$labels['ci'] = 'Failed builds and tests';
$labels['cimain'] = 'Main branch and releases only';
$labels['ciall'] = 'All';
$labels['cinone'] = 'None';
$labels['unsure'] = 'When unsure about an email';
$labels['unsurereview'] = 'Ask me, under Needs review';
$labels['unsuretrack'] = 'Track it';
$labels['unsureskip'] = 'Skip it';
$labels['yourrules'] = 'Your rules';
$labels['ruleshelp'] = 'One rule per line. A rule is text to find in the sender or subject. To check both, separate them with a bar: github.com | security alert. Always track wins over Never track.';
$labels['rulesalways'] = 'Always track';
$labels['rulesnever'] = 'Never track';
$labels['rulesinstructions'] = 'Instructions for the LLM';
$labels['instructionshelp'] = 'In your own words, for example: I am on call for the database. Ignore staging. The LLM usually follows these, while the rules above always apply.';
$labels['learned'] = 'What the LLM has learned from you';
$labels['learnedhelp'] = 'Your latest Track and Skip choices, up to 30. The LLM gets them as examples when it judges new emails. Forget removes one from the examples, and from your list if your choice put it there.';
$labels['learnednone'] = 'Nothing yet. Your choices will appear here once you track or skip emails.';
$labels['forget'] = 'Forget';
$labels['display'] = 'Display';
$labels['hideskipped'] = 'Hide skipped emails';
$labels['hideskippedhelp'] = 'Removes the Skipped emails list from the sidebar. Emails are still checked and skipped as before, and Needs review stays.';

$messages = [];
$messages['noupdates'] = 'No updates yet';
$messages['noitems'] = 'No action items';
$messages['itemsfailed'] = 'Could not load action items';
$messages['runsfailed'] = 'Could not check the last update';
$messages['lastrunfailed'] = 'Last update failed. Items may be out of date.';
$messages['updatefailed'] = 'Could not update the action item';
$messages['clearfailed'] = 'Could not clear the list';
$messages['savedtrack'] = 'Tracked.';
$messages['savedskip'] = 'Skipped.';
$messages['savedexample'] = 'The LLM will take it as an example.';
$messages['savedrule'] = 'Your rule was saved.';
$messages['forgotten'] = 'Your choice was forgotten.';
$messages['wordsmissing'] = 'The subject of this email does not contain this text';
$messages['rulefirst'] = 'Remove this rule first, or it would still apply: $rule';
$messages['rulesfull'] = 'There are too many rules. Remove some in the preferences first.';
$messages['emailnotfound'] = 'Could not find this email. It may have been deleted.';
