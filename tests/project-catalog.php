<?php
declare(strict_types=1);
require __DIR__.'/../server/beget-api/project_catalog.php';
$cache=tempnam(sys_get_temp_dir(),'catalog-');
$p=['id'=>'test','name'=>'Пример','type'=>'compact','tag'=>'1 спальня','desc'=>'',
    'revision'=>'0123456789abcdef','path'=>'/projects/test.html','meta'=>['30 м²'],
    'image'=>'test.png','plan'=>'studio/album/93.webp','upperPlan'=>'studio/album/93b.webp'];
function check_feed(bool $condition): void {
    if (!$condition) throw new RuntimeException('Invalid site catalogue behaviour');
}
try {
    $read=fn($rows)=>fn()=>json_encode(['version'=>1,'projects'=>$rows]);
    $down=fn()=>null;
    check_feed(eft_site_catalog(true,$down,$cache)['projects']===null);
    $first=eft_site_catalog(true,$read([$p]),$cache);
    check_feed(!$first['stale'] && $first['projects']===[$p]);
    foreach ([[],[$p,$p],[['image'=>'../test.png']+$p],[['plan'=>'https://example.org/a.png']+$p]] as $bad) {
        $backup=eft_site_catalog(true,$read($bad),$cache);
        check_feed($backup['stale'] && $backup['projects']===[$p]);
    }
    $new=['id'=>'other','path'=>'/projects/other.html']+$p;
    check_feed(eft_site_catalog(true,$read([$new]),$cache)['projects']===[$new]);
    check_feed(eft_site_catalog(true,$down,$cache)['projects']===[$new]);
} finally { @unlink($cache); }
echo "Catalogue validation, replacement and fallback passed\n";
