<?php

// Roundcube's own defaults, with logs sent to a throwaway file
require RCUBE_LIB_DIR . '../../../config/defaults.inc.php';

$config['log_driver'] = 'file';
$config['log_dir'] = sys_get_temp_dir();
$config['log_file_ext'] = '.ai_inbox_test.log';
