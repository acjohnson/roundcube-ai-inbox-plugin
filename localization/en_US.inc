<?php

// To add a language, copy this file (for example to de_DE.inc) and translate
// the texts on the right. Keep $n, $date and $sender. Missing texts stay in English.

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
$labels['notetrack'] = 'Added to your items';
$labels['noteskip'] = 'Skipped';
$labels['noteunlike'] = 'Similar emails will be more likely to be skipped';
$labels['notealways'] = 'Always tracking $sender';
$labels['notenever'] = 'Never tracking $sender';

$labels['justnow'] = 'just now';
$labels['minutesago'] = '$nm ago';
$labels['hoursago'] = '$nh ago';
$labels['daysago'] = '$nd ago';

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
$messages['emailnotfound'] = 'Could not find this email. It may have been deleted.';
