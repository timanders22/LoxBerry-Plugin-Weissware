<?php
/* Angaben fuer den Healthcheck (bin/healthcheck, gesund.php). */
return array(
    'name' => 'Weissware Cloud',
    'bibliothek' => 'html/ww_lib.php',
    'lage' => 'ww_gesund_lage',
    'takt' => array('cron.01min'),
    'konfig' => array('weissware.json' => '.backup.weissware.json', 'zugang.json' => '.backup.zugang.json'),
);
