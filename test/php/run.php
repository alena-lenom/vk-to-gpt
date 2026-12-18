<?php
declare(strict_types=1);
require __DIR__.'/../../php/ReadOnly.php';
require __DIR__.'/../../php/WriteTools.php';
require __DIR__.'/../../php/PhotoPublisher.php';
require __DIR__.'/../../php/VkIdTokenStore.php';
require __DIR__.'/../../php/VkClient.php';
require __DIR__.'/../../php/WallCollector.php';
require __DIR__.'/../../php/MediaReader.php';
require __DIR__.'/../../php/SapiEventReader.php';
require __DIR__.'/../../php/Security.php';
use VkToGpt\ReadOnlyTools as Tools;
use VkToGpt\VkClient;
use VkToGpt\WriteTools;

putenv('VK_PERSONAL_OWNER_ID=1');
putenv('VK_COMMUNITY_ID=2');

$n = 0;
function check(bool $ok): void { global $n; ++$n; if (!$ok) throw new RuntimeException('Check '.$n.' failed'); }
function rejects(Closure $run, string $text): void {
    try { $run(); } catch (Throwable $e) { check(str_contains($e->getMessage(), $text)); return; }
    throw new RuntimeException('Expected rejection: '.$text);
}
foreach ([false, '', ' ', "bad\ntoken"] as $secret) check(!VkToGpt\authorized($secret, 'Bearer fake'));
foreach ([null, '', 'Basic fake', 'Bearer wrong', 'Bearer fake extra', 'Bearer fake,fake'] as $header) check(!VkToGpt\authorized('fake', $header));
check(VkToGpt\authorized('fake', 'bearer fake'));
check(count(Tools::definitions()) === 15);
$cases = [
    ['vk_wall_get', ['owner_id'=>-2], ['wall.get', ['owner_id'=>-2,'count'=>20]]],
    ['vk_wall_get', ['owner_id'=>1], ['wall.get', ['owner_id'=>1,'count'=>20]]],
    ['vk_wall_collect', ['owner_id'=>-2,'limit'=>250], ['wall.get', ['owner_id'=>-2,'limit'=>250,'offset'=>0]]],
    ['vk_sapi_wall_replies', ['group_id'=>2], ['sapi.callback.wall_reply_new',['group_id'=>2,'limit'=>20,'since'=>0]]],
    ['vk_wall_get_by_id', ['posts'=>' -2_2 '], ['wall.getById',['posts'=>'-2_2']]],
    ['vk_wall_get_comments', ['owner_id'=>-2,'post_id'=>2,'offset'=>0], ['wall.getComments',['owner_id'=>-2,'count'=>20,'offset'=>0,'post_id'=>2]]],
    ['vk_users_get', ['user_ids'=>'1'], ['users.get',['user_ids'=>'1']]],
    ['vk_groups_get_by_id', ['group_id'=>2], ['groups.getById',['group_ids'=>'2']]],
    ['vk_stats_get', ['group_id'=>2], ['stats.get',['group_id'=>2,'interval'=>'day']]],
    ['vk_post_reach', ['group_id'=>2,'post_ids'=>'3,4'], ['stats.getPostReach',['owner_id'=>-2,'post_ids'=>'3,4']]],
    ['vk_partner_stats_general_total', ['target'=>'community','timestamp_from'=>'100','timestamp_to'=>'200','filters'=>'owner,post','fields'=>'reach,views'], ['partnerStats.getGeneralStatsTotal',['owner_id'=>-2,'timestamp_from'=>'100','timestamp_to'=>'200','filters'=>'owner,post','fields'=>'reach,views']]],
    ['vk_partner_stats_general_total', ['target'=>'personal','timestamp_from'=>'100','timestamp_to'=>'200'], ['partnerStats.getGeneralStatsTotal',['owner_id'=>1,'timestamp_from'=>'100','timestamp_to'=>'200']]],
    ['vk_partner_stats_general_by_period', ['group_id'=>2,'timestamp_from'=>'100','timestamp_to'=>'200','interval'=>'week','filters'=>'post','fields'=>'reach,comments'], ['partnerStats.getGeneralStatsByPeriod',['owner_id'=>-2,'timestamp_from'=>'100','timestamp_to'=>'200','interval'=>'week','filters'=>'post','fields'=>'reach,comments']]],
    ['vk_partner_stats_content_all_time', ['target'=>'community','content_type'=>'post','content_ids'=>'3,4'], ['partnerStats.getContentStatsAllTime',['owner_id'=>-2,'content_type'=>'post','content_ids'=>'3,4']]],
    ['vk_partner_stats_content_all_time', ['target'=>'personal','content_type'=>'story','content_ids'=>'3'], ['partnerStats.getContentStatsAllTime',['owner_id'=>1,'content_type'=>'story','content_ids'=>'3']]],
    ['vk_partner_stats_content_by_period', ['group_id'=>2,'content_type'=>'video','content_ids'=>'3','timestamp_from'=>'100','timestamp_to'=>'200'], ['partnerStats.getContentStatsByPeriod',['owner_id'=>-2,'timestamp_from'=>'100','timestamp_to'=>'200','content_type'=>'video','content_ids'=>'3']]],
];
foreach ($cases as [$name,$args,$expected]) check(Tools::resolve($name,$args) === $expected);
foreach ([['owner_id'=>'1'],['owner_id'=>1.0],['owner_id'=>1,'count'=>101],['owner_id'=>1,'count'=>null],['owner_id'=>1,'filter'=>null],['owner_id'=>1,'access_token'=>'x'],['owner_id'=>1,'offset'=>10000001]] as $args) rejects(fn()=>Tools::resolve('vk_wall_get',$args), '');
rejects(fn()=>Tools::resolve('vk_wall_collect',['owner_id'=>-2,'limit'=>301]),'limit');
rejects(fn()=>Tools::resolve('vk_wall_collect',['owner_id'=>-999]),'configured');
rejects(fn()=>Tools::resolve('vk_sapi_wall_replies',['group_id'=>999]),'configured');
rejects(fn()=>Tools::resolve('vk_sapi_wall_replies',['group_id'=>2,'limit'=>51]),'limit');
rejects(fn()=>Tools::resolve('__proto__',[]),'blocked');
rejects(fn()=>Tools::resolve('vk_wall_post',[]),'blocked');
rejects(fn()=>Tools::resolve('vk_stats_get',['group_id'=>2,'timestamp_from'=>2,'timestamp_to'=>1]),'period');
rejects(fn()=>Tools::resolve('vk_partner_stats_general_total',['target'=>'community','timestamp_from'=>'2','timestamp_to'=>'1']),'period');
rejects(fn()=>Tools::resolve('vk_partner_stats_general_by_period',['group_id'=>2,'timestamp_from'=>'0','timestamp_to'=>'2678401','interval'=>'day']),'maximum');
rejects(fn()=>Tools::resolve('vk_partner_stats_general_by_period',['group_id'=>2,'timestamp_from'=>'0','timestamp_to'=>'15984001','interval'=>'week']),'maximum');
rejects(fn()=>Tools::resolve('vk_partner_stats_content_by_period',['group_id'=>2,'content_type'=>'post','content_ids'=>'1','timestamp_from'=>'0','timestamp_to'=>'31622401']),'maximum');
rejects(fn()=>Tools::resolve('vk_partner_stats_content_all_time',['target'=>'community','content_ids'=>'1']),'content_type');
rejects(fn()=>Tools::resolve('vk_partner_stats_content_all_time',['target'=>'community','content_type'=>'post','content_ids'=>'1,0']),'content_ids');
rejects(fn()=>Tools::resolve('vk_partner_stats_content_all_time',['target'=>'community','content_type'=>'video','content_ids'=>'1']),'content_type');
rejects(fn()=>Tools::resolve('vk_partner_stats_content_all_time',['target'=>'community','content_type'=>'post','content_ids'=>implode(',',range(1,101))]),'content_ids');
rejects(fn()=>Tools::resolve('vk_partner_stats_content_all_time',['target'=>'personal','content_type'=>'post','content_ids'=>'1']),'only supported for communities');
rejects(fn()=>Tools::resolve('vk_partner_stats_general_total',['target'=>'personal','timestamp_from'=>'1','timestamp_to'=>'2','filters'=>'post']),'only supported for community');
rejects(fn()=>Tools::resolve('vk_partner_stats_general_by_period',['group_id'=>2,'timestamp_from'=>'1','timestamp_to'=>'2','interval'=>'day','fields'=>'reach,friend_action']),'fields');
rejects(fn()=>Tools::resolve('vk_partner_stats_general_total',['target'=>'community','timestamp_from'=>1,'timestamp_to'=>'2']),'timestamp_from');
rejects(fn()=>Tools::resolve('vk_partner_stats_general_total',['target'=>'community','timestamp_from'=>'1','timestamp_to'=>'4102444801']),'timestamp_to');
check(Tools::resolve('vk_partner_stats_general_total',['target'=>'community','timestamp_from'=>'1','timestamp_to'=>'40000000'])[1]['timestamp_to']==='40000000');
rejects(fn()=>Tools::resolve('vk_wall_get_by_id',['posts'=>'1_2;wall.post']),'posts');
rejects(fn()=>Tools::resolve('vk_wall_get',['owner_id'=>-999]),'Target is not configured');
rejects(fn()=>Tools::resolve('vk_users_get',['user_ids'=>'2']),'Target is not configured');
rejects(fn()=>Tools::resolve('vk_wall_get_by_id',['posts'=>'-2_3,1_4']),'one configured wall');
check(count(WriteTools::definitions()) === 8);
check(WriteTools::resolve('vk_wall_post',['target'=>'personal','message'=>' Hello '],'123','456')[0] === 'wall.post');
[$method,$params,$target] = WriteTools::resolve('vk_wall_post',['target'=>'community','message'=>'Text'],'123','456');
check($method==='wall.post' && $target==='community' && $params['owner_id']===-456 && $params['from_group']===1);
[$method,$params,$target] = WriteTools::resolve('vk_wall_edit',['target'=>'personal','post_id'=>7,'message'=>'Edit'],'123','456');
check($method==='wall.edit' && $target==='personal' && $params===['owner_id'=>123,'post_id'=>7,'message'=>'Edit']);
rejects(fn()=>WriteTools::resolve('vk_wall_post',['target'=>'personal','message'=>'x', 'owner_id'=>999],'123','456'),'Unknown argument');
rejects(fn()=>WriteTools::resolve('vk_wall_post',['target'=>'community','message'=>'x'],'123',null),'configured');
rejects(fn()=>WriteTools::resolve('vk_wall_post',['target'=>'personal','message'=>'  '],'123','456'),'message');
rejects(fn()=>WriteTools::resolve('vk_wall_edit',['target'=>'community','post_id'=>'7','message'=>'x'],'123','456'),'post_id');
$writeRequests=[];
$writeClient = new VkClient('service-token','user-token',function($url,$body) use (&$writeRequests) {
    parse_str($body,$params); $writeRequests[]=[$url,$params]; return [200,'{"response":{"post_id":9}}'];
},null,'community-token');
check($writeClient->call('wall.post',['owner_id'=>-456,'message'=>'Text','random_id'=>8,'from_group'=>1],'community')===['post_id'=>9]);
check($writeRequests[0][1]['access_token']==='community-token' && $writeRequests[0][1]['owner_id']==='-456');
[$method,$params,$target] = WriteTools::resolve('vk_wall_create_comment',['target'=>'community','post_id'=>9,'message'=>'Reply','reply_to_comment'=>4],'123','456');
check($method==='wall.createComment' && $target==='community' && $params['owner_id']===-456 && $params['post_id']===9 && $params['reply_to_comment']===4 && strlen($params['guid'])===32);
check(WriteTools::resolve('vk_wall_create_comment',['target'=>'personal','post_id'=>9,'message'=>'Comment'],'123','456')[2]==='personal');
rejects(fn()=>WriteTools::resolve('vk_wall_create_comment',['target'=>'community','post_id'=>9,'message'=>'x','reply_to_comment'=>'4'],'123','456'),'reply_to_comment');
$writeClient->call('wall.createComment',['owner_id'=>-456,'post_id'=>9,'message'=>'Reply','guid'=>'g'],'community');
check($writeRequests[1][1]['access_token']==='community-token' && $writeRequests[1][1]['owner_id']==='-456' && $writeRequests[1][1]['post_id']==='9');
$writeClient->call('wall.edit',['owner_id'=>123,'post_id'=>9,'message'=>'Edit'],'personal');
check($writeRequests[2][1]['access_token']==='user-token' && $writeRequests[2][1]['owner_id']==='123');
$writeAttempts=0;
$writeLimited=new VkClient('service','user',function() use (&$writeAttempts) { ++$writeAttempts; return [200,'{"error":{"error_code":6}}']; },function(){},'community');
rejects(fn()=>$writeLimited->call('wall.post',['owner_id'=>-1,'message'=>'x'],'community'),'error 6');
check($writeAttempts===1);

rejects(fn()=>Tools::resolve('vk_users_get',['user_ids'=>"1\n2"]),'user_ids');
$requests=[]; $waits=[]; $attempt=0;
$client = new VkClient('fake-service','fake-user',function($url,$body) use (&$requests,&$attempt) {
    parse_str($body,$params); $requests[]=[$url,$params];
    return [200,json_encode(++$attempt === 1 ? ['error'=>['error_code'=>6,'request_params'=>['secret']]] : ['response'=>['items'=>[]]])];
},function($delay) use (&$waits) { $waits[]=$delay; });
check($client->call('wall.get',['owner_id'=>-2,'offset'=>10,'access_token'=>'injected','v'=>'0','method'=>'wall.post']) === ['items'=>[]]);
check(count($requests)===2 && $waits===[500000]);
check($requests[0]===['https://api.vk.com/method/wall.get',['owner_id'=>'-2','offset'=>'10','access_token'=>'fake-service','v'=>'5.199']]);
$personalAttempts=[];
$personalClient=new VkClient('fake-service','fake-user',function($url,$body) use (&$personalAttempts) {
    parse_str($body,$params); $personalAttempts[]=$params['access_token'];
    return [200,'{"error":{"error_code":27}}'];
});
$personalError=null;
try { $personalClient->call('wall.get',['owner_id'=>1]); }
catch (VkToGpt\VkApiException $e) { $personalError=$e; }
check($personalAttempts===['fake-user']);
check($personalError instanceof VkToGpt\VkApiException && $personalError->credentialType==='user' && $personalError->vkCode===27);
$deniedAttempts=0;
$deniedClient=new VkClient('fake-service','fake-user',function() use (&$deniedAttempts) {
    ++$deniedAttempts; return [200,'{"error":{"error_code":15}}'];
});
rejects(fn()=>$deniedClient->call('wall.get',['owner_id'=>1]),'error 15');
check($deniedAttempts===1);



$client->call('stats.get'); check($requests[2][1]['access_token']==='fake-user');

// The schema map and target preference select one credential class before any request.
$mappedActors=[];
$mappedClient=new VkClient('service-key','user-token',function($url,$body) use (&$mappedActors) {
    parse_str($body,$params);
    $mappedActors[]=[basename(parse_url($url,PHP_URL_PATH)),$params['access_token']];
    return [200,'{"response":[]}'];
},null,'community-key');
$mappedClient->call('users.get',['user_ids'=>'1']);
$mappedClient->call('groups.getById',['group_ids'=>'2']);
$mappedClient->call('wall.get',['owner_id'=>1]);
$mappedClient->call('wall.get',['owner_id'=>-2]);
$mappedClient->call('wall.getById',['posts'=>'1_3']);
$mappedClient->call('wall.getById',['posts'=>'-2_3']);
$mappedClient->call('wall.getComments',['owner_id'=>1,'post_id'=>3]);
$mappedClient->call('wall.getComments',['owner_id'=>-2,'post_id'=>3]);
$mappedClient->call('stats.get',['group_id'=>2]);
$mappedClient->call('stats.getPostReach',['owner_id'=>-2,'post_ids'=>'3']);
$mappedClient->call('partnerStats.getGeneralStatsTotal',['owner_id'=>-2,'timestamp_from'=>1,'timestamp_to'=>2]);
$mappedClient->call('partnerStats.getGeneralStatsByPeriod',['owner_id'=>-2,'timestamp_from'=>1,'timestamp_to'=>2,'interval'=>'day']);
$mappedClient->call('partnerStats.getContentStatsAllTime',['owner_id'=>-2,'content_type'=>'post','content_ids'=>'3']);
$mappedClient->call('partnerStats.getContentStatsByPeriod',['owner_id'=>-2,'content_type'=>'post','content_ids'=>'3','timestamp_from'=>1,'timestamp_to'=>2]);
$mappedClient->call('partnerStats.getGeneralStatsTotal',['owner_id'=>123,'timestamp_from'=>'1','timestamp_to'=>'2']);
$mappedClient->call('wall.post',['owner_id'=>1,'message'=>'x'],'personal');
$mappedClient->call('wall.post',['owner_id'=>-2,'message'=>'x'],'community');
$mappedClient->call('wall.edit',['owner_id'=>1,'post_id'=>3,'message'=>'x'],'personal');
$mappedClient->call('wall.createComment',['owner_id'=>1,'post_id'=>3,'message'=>'x'],'personal');
$mappedClient->call('wall.createComment',['owner_id'=>-2,'post_id'=>3,'message'=>'x'],'community');
check($mappedActors === [
    ['users.get','service-key'],
    ['groups.getById','service-key'],
    ['wall.get','user-token'],
    ['wall.get','service-key'],
    ['wall.getById','user-token'],
    ['wall.getById','service-key'],
    ['wall.getComments','user-token'],
    ['wall.getComments','service-key'],
    ['stats.get','user-token'],
    ['stats.getPostReach','user-token'],
    ['partnerStats.getGeneralStatsTotal','community-key'],
    ['partnerStats.getGeneralStatsByPeriod','community-key'],
    ['partnerStats.getContentStatsAllTime','community-key'],
    ['partnerStats.getContentStatsByPeriod','community-key'],
    ['partnerStats.getGeneralStatsTotal','user-token'],
    ['wall.post','user-token'],
    ['wall.post','community-key'],
    ['wall.edit','user-token'],
    ['wall.createComment','user-token'],
    ['wall.createComment','community-key'],
]);
foreach (['wall.delete','messages.send','__proto__','wall.get/../wall.post'] as $method) rejects(fn()=>$client->call($method),'blocked');
check(count($requests)===3);
rejects(fn()=>(new VkClient('fake',null))->call('stats.get'),'VK_USER_TOKEN');
rejects(fn()=>(new VkClient('service',null))->call('partnerStats.getGeneralStatsTotal'),'VK_COMMUNITY_TOKEN or VK_USER_TOKEN');
rejects(fn()=>(new VkClient(null,null,communityToken:'community-only'))->call('partnerStats.getGeneralStatsTotal',['owner_id'=>1,'timestamp_from'=>'1','timestamp_to'=>'2']),'VK_USER_TOKEN');
foreach ([fn()=>[200,'not-json fake-secret'],fn()=>[500,'fake-secret'],fn()=>[200,json_encode(['error'=>['error_code'=>'fake-secret','error_msg'=>'fake-secret','request_params'=>['fake-secret']]])],function(){throw new RuntimeException('fake-secret');}] as $fetch) {
    try { (new VkClient('fake-secret',null,$fetch))->call('wall.get'); throw new LogicException('Expected failure'); }
    catch (RuntimeException $e) { check(!str_contains($e->getMessage(),'fake-secret')); }
}
$attempt=0; $waits=[];
$limited = new VkClient('fake',null,function() use (&$attempt) { ++$attempt; return [200,'{"error":{"error_code":6}}']; },function($d) use (&$waits){$waits[]=$d;});
rejects(fn()=>$limited->call('wall.get'),'error 6'); check($attempt===4 && $waits===[500000,1000000,2000000]);
// Community credentials may read group identity, never substitute for user-only reads.
$communityReads=[];
$communityRead=new VkClient(null,null,function($url,$body) use (&$communityReads) {
    parse_str($body,$params); $communityReads[]=$params;
    return [200,'{"response":{"groups":[{"id":2}]}}'];
},communityToken:'fake-community');
check($communityRead->call('groups.getById',['group_ids'=>'2'])===['groups'=>[['id'=>2]]]);
check($communityReads[0]['access_token']==='fake-community');
rejects(fn()=>$communityRead->call('wall.get',['owner_id'=>-2]),'VK_ID_SERVICE_TOKEN or VK_USER_TOKEN');
rejects(fn()=>$communityRead->call('stats.get',['group_id'=>2]),'VK_USER_TOKEN');
check($communityRead->call('partnerStats.getGeneralStatsTotal',['owner_id'=>-2,'timestamp_from'=>1,'timestamp_to'=>2])===['groups'=>[['id'=>2]]]);
check($communityReads[1]['access_token']==='fake-community' && count($communityReads)===2);
$preferred=[];
$preferredFetch=function($url,$body) use (&$preferred) {parse_str($body,$params); $preferred[]=$params['access_token']; return [200,'{"response":[]}'];};
(new VkClient('fake-service','fake-user',$preferredFetch,communityToken:'fake-community'))->call('groups.getById');
(new VkClient(null,'fake-user',$preferredFetch,communityToken:'fake-community'))->call('groups.getById');
check($preferred===['fake-service','fake-user']);
// A VK error never switches the call to another credential actor.
$typeAttempts=[];
$typeClient=new VkClient('fake-service','fake-user',function($url,$body) use (&$typeAttempts) {
    parse_str($body,$params); $typeAttempts[]=$params['access_token'];
    return [200,'{"error":{"error_code":28,"error_msg":"do not print secret"}}'];
});
$typeError=null;
try { $typeClient->call('wall.getById',['posts'=>'-2_3']); }
catch (VkToGpt\VkApiException $e) { $typeError=$e; }
check($typeAttempts === ['fake-service']);
check($typeError instanceof VkToGpt\VkApiException && $typeError->credentialType==='service' && $typeError->vkCode===28);

// A 1051 keeps the selected public-read credential visible without leaking VK's payload.
$lastErrorAttempts=[];
$lastError=new VkClient('fake-service','fake-user',function($url,$body) use (&$lastErrorAttempts) {
    parse_str($body,$params); $lastErrorAttempts[]=$params['access_token'];
    return [200,'{"error":{"error_code":1051,"error_msg":"private-secret","request_params":[{"key":"access_token","value":"private-secret"}]}}'];
});
try {
    $lastError->call('wall.getById',['posts'=>'-2_3']);
    throw new LogicException('Expected VK error');
} catch (VkToGpt\VkApiException $e) {
    check($e->vkCode===1051 && $e->getMessage()==='VK API error 1051');
    check($e->credentialType==='service' && $lastErrorAttempts===['fake-service']);
    check(!str_contains($e->getMessage(),'private-secret'));
}

$batchRequests = [];
$batchClient = new VkClient('fake-service', null, function($url, $body) use (&$batchRequests) {
    parse_str($body, $params);
    $batchRequests[] = $params;
    $start = (int)$params['offset'];
    $end = min(235, $start + (int)$params['count']);
    $posts = [];
    for ($i = $start; $i < $end; ++$i) {
        $posts[] = ['id' => $i + 1, 'owner_id' => $i === 1 ? 123 : -2,
            'from_id' => -2, 'date' => 1700000000 + $i,
            'views' => ['count' => $i + 10], 'likes' => ['count' => 0]];
    }
    return [200, json_encode(['response' => ['count' => 235, 'items' => $posts]], JSON_THROW_ON_ERROR)];
});
$full = VkToGpt\WallCollector::collect($batchClient, ['owner_id' => -2, 'limit' => 300]);
check($full['coverage'] === 'COMPLETE' && $full['reported_total'] === 235);
check($full['fetched'] === 235 && $full['pages'] === 3 && $full['next_offset'] === null);
check($full['different_owner_posts'] === 1 && $full['items'][1]['post_key'] === '123_2');
check($full['items'][0]['likes'] === 0 && $full['items'][0]['comments'] === null);
$ownedSummary = $full['post_metric_summary'];
check($ownedSummary['scope'] === 'matching_owner_posts_only' && $ownedSummary['owned_posts'] === 234);
check($ownedSummary['excluded_other_owner_posts'] === 1 && $ownedSummary['coverage'] === 'COMPLETE');
check($ownedSummary['metric_basis'] === 'current_cumulative_post_counters_not_period_activity');
check($ownedSummary['metrics']['views']['available_posts'] === 234);
check($ownedSummary['metrics']['views']['missing_posts'] === 0 && $ownedSummary['metrics']['views']['status'] === 'AVAILABLE');
check($ownedSummary['metrics']['likes'] === ['sum_known'=>0, 'available_posts'=>234, 'missing_posts'=>0, 'status'=>'AVAILABLE']);
check($ownedSummary['metrics']['comments'] === ['sum_known'=>0, 'available_posts'=>0, 'missing_posts'=>234, 'status'=>'UNAVAILABLE']);
check($ownedSummary['metrics']['reposts']['missing_posts'] === 234);
$partialCounters = new VkClient('fake-service', null, fn() => [200, '{"response":{"count":3,"items":[{"id":1,"owner_id":-2,"views":{"count":0},"likes":{"count":0}},{"id":2,"owner_id":-2,"views":{"count":8},"likes":{"count":1}},{"id":3,"owner_id":-2,"likes":{"count":2}}]}}']);
$partialCounterSummary = VkToGpt\WallCollector::collect($partialCounters, ['owner_id'=>-2,'limit'=>3])['post_metric_summary'];
check($partialCounterSummary['metrics']['views'] === ['sum_known'=>8,'available_posts'=>2,'missing_posts'=>1,'status'=>'PARTIAL']);
check($partialCounterSummary['metrics']['likes'] === ['sum_known'=>3,'available_posts'=>3,'missing_posts'=>0,'status'=>'AVAILABLE']);
check(array_column($batchRequests, 'count') === ['100', '100', '100']);
check(array_column($batchRequests, 'offset') === ['0', '100', '200']);
check(!array_key_exists('limit', $batchRequests[0]) && $batchRequests[0]['access_token'] === 'fake-service');
$partial = VkToGpt\WallCollector::collect($batchClient, ['owner_id' => -2, 'limit' => 100, 'offset' => 100]);
check($partial['coverage'] === 'PARTIAL' && $partial['next_offset'] === 200);
check($partial['fetched'] === 100 && $partial['items'][0]['post_key'] === '-2_101');
rejects(fn() => VkToGpt\WallCollector::collect($batchClient, ['owner_id' => -2, 'limit' => 301]), 'bounds');
$invalidPage = new VkClient('fake-service', null, fn() => [200,'{"response":{"count":2,"items":[{"id":"bad"}]}}']);
rejects(fn() => VkToGpt\WallCollector::collect($invalidPage, ['owner_id' => -2, 'limit' => 10]), 'identity');
$query = ['group_id' => 2, 'limit' => 10];
check(VkToGpt\SapiEventReader::read(null, $query)['status'] === 'NOT_CONFIGURED');
$dir = sys_get_temp_dir().'/vk-sapi-events-test-'.bin2hex(random_bytes(4));
check(mkdir($dir, 0700));
$file = $dir.'/event-'.str_repeat('a', 64).'.json';
$event = ['platform'=>'VK','source'=>['type'=>'community','group_id'=>2],
    'event_type'=>'wall_reply_new','processing_status'=>'ACCEPTED',
    'received_at'=>'2026-09-20T12:00:00+00:00',
    'interaction'=>['comment_id'=>5,'post_id'=>7,'post_owner_id'=>-2,
        'author_id'=>8,'date'=>1789905600,'text'=>'hello'],
    'secret'=>'must-not-appear'];
try {
    check(file_put_contents($file,json_encode($event,JSON_THROW_ON_ERROR))!==false);
    $observed=VkToGpt\SapiEventReader::read($dir,$query);
    check($observed['status']==='AVAILABLE' && $observed['observed_matching_events']===1);
    check($observed['items'][0]['comment_id']===5 && $observed['items'][0]['text_excerpt']==='hello');
    check(!str_contains(json_encode($observed),'must-not-appear'));
    check(VkToGpt\SapiEventReader::read($dir,['group_id'=>2,'since'=>1789905700])['observed_matching_events']===0);
    check(VkToGpt\SapiEventReader::read($dir,['group_id'=>2,'post_id'=>99])['observed_matching_events']===0);
    $event['source']['group_id']=3;
    file_put_contents($file,json_encode($event,JSON_THROW_ON_ERROR));
    rejects(fn()=>VkToGpt\SapiEventReader::read($dir,$query),'provenance');
} finally {
    @unlink($file);
    @rmdir($dir);
}
// Photo publishing uses mocked VK and upload transport only.
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l2kAAAAASUVORK5CYII=';
$photoCalls = [];
$photoClient = new VkClient('service', 'user', function($url, $body) use (&$photoCalls) {
    parse_str($body, $params);
    $method = basename($url);
    $photoCalls[] = [$method, $params];
    return [200, json_encode(['response' => match ($method) {
        'photos.getWallUploadServer' => ['upload_url' => 'https://pu.vk.com/upload.php'],
        'photos.saveWallPhoto' => [['owner_id' => -2, 'id' => 42]],
        'wall.post' => ['post_id' => 7],
        default => throw new RuntimeException('Unexpected method'),
    }], JSON_THROW_ON_ERROR)];
}, communityToken: 'group');
[$method, $params, $target] = WriteTools::resolve('vk_wall_post_photo',
    ['target'=>'community','message'=>'Text','photo_base64'=>$png], '1', '2');
check($method === 'wall.post');
$result = VkToGpt\PhotoPublisher::publish($photoClient, $params, $target, $png,
    function($url, $bytes, $mime) use ($png) {
        check($url === 'https://pu.vk.com/upload.php' && $bytes === base64_decode($png) && $mime === 'image/png');
        return ['server'=>1,'photo'=>'receipt','hash'=>'hash'];
    });
check($result === ['post_id'=>7]);
check(array_column($photoCalls, 0) === ['photos.getWallUploadServer','photos.saveWallPhoto','wall.post']);
check($photoCalls[0][1]['group_id'] === '2' && $photoCalls[0][1]['access_token'] === 'user');
check($photoCalls[1][1]['group_id'] === '2' && $photoCalls[2][1]['attachments'] === 'photo-2_42');
rejects(fn()=>VkToGpt\PhotoPublisher::publish($photoClient, $params, $target, 'invalid!'), 'photo');
check(count($photoCalls) === 3);
$badUrlCalls = 0;
$badUrlClient = new VkClient('service', 'user', function() {
    return [200, '{"response":{"upload_url":"https://vk.com.evil.example/upload"}}'];
});
try {
    VkToGpt\PhotoPublisher::publish($badUrlClient, $params, $target, $png,
        function() use (&$badUrlCalls) { ++$badUrlCalls; return []; });
    throw new RuntimeException('Expected invalid upload address');
} catch (RuntimeException $error) {
    check($error->getMessage() === 'Invalid VK upload address');
}
check($badUrlCalls === 0);
// Resolve the user credential lazily, without changing actors after a refusal.
$providerCalls = 0;
$providerFetch = function($url, $body) use (&$providerRequests) {
    parse_str($body, $params);
    $providerRequests[] = $params['access_token'];
    return [200, '{"response":[]}'];
};
$providerRequests = [];
$providerClient = new VkClient('service', null, $providerFetch, communityToken: 'group',
    userTokenProvider: function() use (&$providerCalls) { ++$providerCalls; return 'fresh-user'; });
$providerClient->call('wall.get', ['owner_id'=>-2]);
check($providerCalls === 0 && $providerRequests === ['service']);
$providerClient->call('photos.getWallUploadServer', ['group_id'=>2], 'community');
check($providerCalls === 1 && $providerRequests === ['service','fresh-user']);
$staticClient = new VkClient(null, 'static-user', $providerFetch,
    userTokenProvider: function() { throw new RuntimeException('Unexpected provider call'); });
$staticClient->call('stats.get', ['group_id'=>2]);
check(end($providerRequests) === 'static-user');
$failedProvider = new VkClient('service', null, $providerFetch,
    userTokenProvider: function() { throw new RuntimeException('secret'); });
rejects(fn()=>$failedProvider->call('stats.get', ['group_id'=>2]), 'credential unavailable');
// Media responses are filtered to the requested owner and omit URLs and access keys.
check(Tools::resolve('vk_stories_get',['target'=>'personal'],'1','2') === ['stories.get',['owner_id'=>1]]);
check(Tools::resolve('vk_video_get',['target'=>'community','count'=>3],'1','2') === ['video.get',['owner_id'=>-2,'count'=>3,'offset'=>0]]);
rejects(fn()=>Tools::resolve('vk_video_get',['target'=>'community','count'=>101],'1','2'),'count');
rejects(fn()=>Tools::resolve('vk_stories_get',['target'=>'other'],'1','2'),'target');
$mediaActors = [];
$mediaClient = new VkClient('service', 'user', function($url,$body) use (&$mediaActors) {
    parse_str($body,$p);
    $mediaActors[] = [$p['access_token'], basename($url)];
    $items = basename($url) === 'stories.get'
        ? [['grouped'=>[['stories'=>[['owner_id'=>-2,'id'=>5,'access_key'=>'secret'],['owner_id'=>9,'id'=>6]]]]]]
        : [['owner_id'=>-2,'id'=>7,'views'=>0,'access_key'=>'secret','player'=>'private'],['owner_id'=>9,'id'=>8]];
    return [200,json_encode(['response'=>['count'=>3,'items'=>$items]],JSON_THROW_ON_ERROR)];
}, communityToken:'group');
$stories = VkToGpt\MediaReader::read($mediaClient,'stories.get',['owner_id'=>-2]);
check($stories['items'] === [['owner_id'=>-2,'id'=>5]] && $stories['coverage'] === 'AVAILABLE_FEED_ONLY');
$videos = VkToGpt\MediaReader::read($mediaClient,'video.get',['owner_id'=>-2,'count'=>2,'offset'=>0]);
check($videos['items'] === [['owner_id'=>-2,'id'=>7,'views'=>0]] && $videos['next_offset'] === 2);
check($videos['coverage'] === 'PARTIAL' && $videos['skipped_records'] === 1);
check($mediaActors === [['group','stories.get'],['user','video.get']]);
rejects(fn()=>VkToGpt\MediaReader::read($mediaClient,'wall.post',['owner_id'=>1]),'Invalid media');
// Video link saving is target-bound and never publishes to the wall.
[$videoMethod, $videoParams, $videoTarget] = WriteTools::resolve('vk_video_save_link',
    ['target'=>'community','link'=>'https://example.com/video','name'=>'Video'], '1', '2');
check($videoMethod === 'video.save' && $videoTarget === 'community');
check($videoParams === ['link'=>'https://example.com/video','name'=>'Video','wallpost'=>0,'group_id'=>2]);
rejects(fn()=>WriteTools::resolve('vk_video_save_link',
    ['target'=>'personal','link'=>'http://example.com/video','name'=>'Video'], '1', '2'), 'video link');
rejects(fn()=>WriteTools::resolve('vk_video_save_link',
    ['target'=>'personal','link'=>'https://example.com/video','name'=>'Video','group_id'=>9], '1', '2'), 'Unknown argument');
$videoCalls = [];
$videoClient = new VkClient('service', 'user', function($url,$body) use (&$videoCalls) {
    parse_str($body,$params);
    $videoCalls[] = [basename($url), $params];
    return [200, '{"response":{"owner_id":-2,"video_id":7}}'];
}, communityToken:'group');
$videoClient->call($videoMethod,$videoParams,$videoTarget);
check($videoCalls[0][0] === 'video.save' && $videoCalls[0][1]['access_token'] === 'user'
    && $videoCalls[0][1]['group_id'] === '2');
require_once __DIR__.'/../../php/StoryPublisher.php';
[$sm,$sp,$st] = WriteTools::resolve('vk_story_publish_photo',['target'=>'community','photo_base64'=>$png],'1','2');
check($sm === 'stories.getPhotoUploadServer' && $sp === ['group_id'=>2] && $st === 'community');
$storyCalls = [];
$storyClient = new VkClient('service','user',function($url,$body) use (&$storyCalls) {
    parse_str($body,$p);
    $method = basename($url);
    $storyCalls[] = [$method,$p];
    return [200,json_encode(['response'=>match($method) {
        'stories.getPhotoUploadServer' => ['upload_url'=>'https://pu.vk.com/upload.php'],
        'stories.save' => ['items'=>[['owner_id'=>-2,'id'=>8]]],
        default => throw new RuntimeException('Unexpected method'),
    }],JSON_THROW_ON_ERROR)];
},communityToken:'group');
$storyResult = VkToGpt\StoryPublisher::publish($storyClient,$sp,$st,$png,-2,
    function($url,$bytes,$mime,$field) use ($png) {
        check($field === 'file' && $bytes === base64_decode($png));
        return ['upload_result'=>'receipt'];
    });
check($storyResult === ['owner_id'=>-2,'id'=>8]);
check($storyCalls[0][1]['access_token'] === 'group' && $storyCalls[1][1]['access_token'] === 'group');
check(json_decode($storyCalls[1][1]['upload_results_json'],true) === [['upload_result'=>'receipt']]);
rejects(fn()=>VkToGpt\StoryPublisher::publish($storyClient,$sp,$st,'invalid!',-2),'photo');
check(count($storyCalls) === 2);
require_once __DIR__.'/../../php/VideoUpload.php';
$mp4 = pack('N',16).'ftypisom'.pack('N',0).pack('N',8).'moov'.pack('N',9).'mdat'.'x';
check(VkToGpt\VideoUpload::decode(base64_encode($mp4)) === $mp4);
rejects(fn()=>VkToGpt\VideoUpload::decode(base64_encode('not video')), 'MP4');
[$vm,$vp,$vt] = WriteTools::resolve('vk_video_upload',['target'=>'community','name'=>'Video','video_base64'=>base64_encode($mp4)],'1','2');
check($vm === 'video.save' && $vp['group_id'] === 2 && $vp['wallpost'] === 0);
$vc = new VkClient('service','user',function() {
    return [200,'{"response":{"owner_id":-2,"video_id":9,"upload_url":"https://pu.vk.com/upload.php"}}'];
});
$vr = VkToGpt\VideoUpload::upload($vc,$vp,$vt,-2,base64_encode($mp4),
    function($url,$bytes,$mime,$field) use ($mp4) {
        check($bytes === $mp4 && $mime === 'video/mp4' && $field === 'video_file');
        return ['video_id'=>9];
    });
check($vr === ['owner_id'=>-2,'video_id'=>9]);
[$vsm,$vsp,$vst] = WriteTools::resolve('vk_story_publish_video',
    ['target'=>'community','video_base64'=>base64_encode($mp4)],'1','2');
check($vsm === 'stories.getVideoUploadServer' && $vsp === ['group_id'=>2]);
$storyVideoCalls = [];
$svc = new VkClient('service','user',function($url,$body) use (&$storyVideoCalls) {
    parse_str($body,$p);
    $method = basename($url);
    $storyVideoCalls[] = [$method,$p];
    return [200,json_encode(['response'=>match($method) {
        'stories.getVideoUploadServer' => ['upload_url'=>'https://pu.vk.com/upload.php'],
        'stories.save' => ['items'=>[['owner_id'=>-2,'id'=>11]]],
        default => throw new RuntimeException('Unexpected method'),
    }],JSON_THROW_ON_ERROR)];
},communityToken:'group');
$svr = VkToGpt\VideoUpload::story($svc,$vsp,$vst,-2,base64_encode($mp4),
    function($url,$bytes,$mime,$field) use ($mp4) {
        check($bytes === $mp4 && $mime === 'video/mp4' && $field === 'file');
        return ['upload_result'=>'receipt'];
    });
check($svr === ['owner_id'=>-2,'id'=>11] && count($storyVideoCalls) === 2);
check($storyVideoCalls[0][1]['access_token'] === 'group' && $storyVideoCalls[1][1]['access_token'] === 'group');
rejects(fn()=>VkToGpt\VideoUpload::story($svc,['group_id'=>3],'community',-2,base64_encode($mp4)), 'target');
check(count($storyVideoCalls) === 2);
try {
    VkToGpt\VideoUpload::upload($vc,$vp,$vt,-2,base64_encode($mp4),
        function() { throw new RuntimeException('Transport failure'); });
    throw new RuntimeException('Expected incomplete upload');
} catch (VkToGpt\IncompleteVideoUploadException $error) {
    check($error->ownerId === -2 && $error->videoId === 9);
}
try {
    VkToGpt\VideoUpload::upload($vc,$vp,$vt,-2,base64_encode($mp4),
        function() { return ['video_id'=>10]; });
    throw new RuntimeException('Expected incomplete upload');
} catch (VkToGpt\IncompleteVideoUploadException $error) {
    check($error->videoId === 9);
}
echo "PHP: $n checks passed (mock VK and SAPI events only)\n";
