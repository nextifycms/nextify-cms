<?php
/** Limited XML-RPC bridge. HTTPS application credentials only; no pingbacks or multicall. */
function nx_xml_value($v): string {
    if (is_bool($v)) return '<value><boolean>'.(int)$v.'</boolean></value>';
    if (is_int($v)) return '<value><int>'.$v.'</int></value>';
    if (is_array($v)) {
        if (array_is_list($v)) return '<value><array><data>'.implode('',array_map('nx_xml_value',$v)).'</data></array></value>';
        $s=''; foreach($v as $k=>$x) $s.='<member><name>'.htmlspecialchars((string)$k,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</name>'.nx_xml_value($x).'</member>';
        return '<value><struct>'.$s.'</struct></value>';
    }
    return '<value><string>'.htmlspecialchars((string)$v,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</string></value>';
}
function nx_xml_reply($v,bool $fault=false): never {
    header('Content-Type: text/xml; charset=UTF-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
    echo '<?xml version="1.0" encoding="UTF-8"?><methodResponse>'.($fault?'<fault>'.nx_xml_value($v).'</fault>':'<params><param>'.nx_xml_value($v).'</param></params>').'</methodResponse>'; exit;
}
function nx_xml_fault(int $code,string $message): never { nx_xml_reply(['faultCode'=>$code,'faultString'=>$message],true); }
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { http_response_code(405); header('Allow: POST'); exit; }
if (!class_exists('DOMDocument')) nx_xml_fault(503,'DOM XML extension required');
$raw=file_get_contents('php://input',false,null,0,1048577);
if (!$raw || strlen($raw)>1048576 || preg_match('/<!DOCTYPE|<!ENTITY/i',$raw)) nx_xml_fault(400,'Invalid XML');
$doc=new DOMDocument(); if (!@$doc->loadXML($raw,LIBXML_NONET) || $doc->doctype || $doc->documentElement->tagName!=='methodCall') nx_xml_fault(400,'Invalid XML');
$method=$doc->getElementsByTagName('methodName')->item(0)?->textContent??'';
$methods=['system.listMethods','wp.getUsersBlogs','wp.getPosts','wp.getPost'];
if (!in_array($method,$methods,true)) nx_xml_fault(32601,'Method not supported');
if (!is_file(__DIR__.'/nx-config.php')) nx_xml_fault(503,'Not installed');
try {
    require_once __DIR__.'/nx-config.php'; if (!defined('NX_ABSPATH')) define('NX_ABSPATH',__DIR__.'/');
    require_once __DIR__.'/nx-includes/db.php'; $nx=nx_db_connect();
    require_once __DIR__.'/nx-includes/functions.php'; require_once __DIR__.'/nx-includes/nx-helper.php'; require_once __DIR__.'/nx-includes/nx-settings.php'; nx_initialize_extensions();
    if ($method==='system.listMethods') nx_xml_reply($methods);
    if (!nx_authenticate_bearer()) nx_xml_fault(403,'HTTPS bearer application credential required');
    if ($method==='wp.getUsersBlogs') nx_xml_reply([['blogid'=>'1','blogName'=>(string)get_option('site_name','Nextify'),'url'=>site_url(),'xmlrpc'=>rtrim(site_url(),'/').'/xml-rpc.php','isAdmin'=>nx_foundation_can('manage_options')]]);
    $params=$doc->getElementsByTagName('param');
    $id=$method==='wp.getPost'?(int)($params->item(3)?->textContent??0):0;
    $args=['post_type'=>['post','page'],'per_page'=>50];
    if ($id) $args['id']=$id;
    if ($method==='wp.getPost'&&!$id) nx_xml_fault(400,'Post ID required');
    $rows=[]; foreach(nx_query($args)->posts as $row) { $p=nx_load_single_published_post(null,(int)$row['id'],(string)$row['post_type']); if (!$p) continue; $rows[]=['post_id'=>(string)$p['id'],'post_title'=>$p['title'],'post_content'=>$p['content'],'post_excerpt'=>$p['excerpt']??'','post_type'=>$p['post_type'],'post_status'=>'publish','post_name'=>$p['slug'],'link'=>nx_get_permalink($p)]; }
    if ($method==='wp.getPost') { if (!$rows) nx_xml_fault(404,'Not found'); nx_xml_reply($rows[0]); } nx_xml_reply($rows);
} catch(Throwable $e) { error_log('Nextify XML-RPC: '.get_class($e)); nx_xml_fault(500,'Request failed'); }
