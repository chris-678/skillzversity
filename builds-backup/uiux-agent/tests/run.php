<?php require '/home/elajremo/uiux-agent/lib/uiux-lib.php';
$pass=0;$fail=0;function t($n,$c){global $pass,$fail;echo ($c?'PASS ':'FAIL ').$n."\n";$c?$pass++:$fail++;}
t('allowlist skillzversity',sv_vera_allowed_url('https://skillzversity.com/x'));
t('block external',!sv_vera_allowed_url('https://example.com/x'));
t('block http',!sv_vera_allowed_url('http://skillzversity.com/x'));
$s=sv_vera_load();t('gate requires vet',!empty($s['gate']['require_vet_before_live']));
echo "TOTAL pass=$pass fail=$fail\n";exit($fail?1:0);
