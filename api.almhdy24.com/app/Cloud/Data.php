<?php

declare(strict_types=1);
namespace App\Cloud;

final class Data
{
    private static function where(string $subject): array
    {
        return $subject==='server' ? ['',[]] : [' AND subject=?',[$subject]];
    }

    public static function files(Store $db,string $subject,array $in,int $quota=0,?array $app=null): array
    {
        [$where,$params]=self::where($subject);
        $op=$in['op'] ?? '';
        if ($op==='list') {
            $rows=$db->rows("SELECT id,name,folder,mime,bytes,subject,public,created FROM files WHERE id>? $where ORDER BY id LIMIT 51",
                [Fault::text($in['after'] ?? '',32,true),...$params]);
            return ['files'=>array_slice($rows,0,50),'next'=>count($rows)>50?$rows[49]['id']:null];
        }
        if ($op==='upload') {
            $file=$_FILES['file'] ?? null;
            Fault::check($file && $file['error']===UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name']),'upload_failed');
            $size=filesize($file['tmp_name']);
            Fault::check($size && $size<=1048576,'too_large',413);
            $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            Fault::check(in_array($mime,['image/jpeg','image/png','image/webp','application/pdf','text/plain'],true),'unsupported_type',415);
            $name=Fault::text($file['name'],140);
            $folder=Fault::text($in['folder'] ?? '',120,true);
            $public=($in['public'] ?? '')==='1'?1:0;
            $id=bin2hex(random_bytes(16));
            return $db->atomic(function () use ($db,$quota,$id,$subject,$name,$folder,$size,$mime,$public,$file,$app) {
                StorageBudget::checkFree(dirname($db->path),$size);
                $used=$db->one('SELECT coalesce(sum(bytes),0) n FROM files')['n'];
                Fault::check($used+$size<=$quota*1048576,'quota',409);
                if ($app) {
                    $charged=$app['share_data']?StoragePolicy::localUsage($db,$app)['bytes']:$used;
                    Fault::check($charged+$size<=$app['local_mb']*1048576,'quota',409);
                }
                $db->query('INSERT INTO files VALUES(?,?,?,?,?,?,?,CAST(? AS BLOB),?)',
                    [$id,$subject,$name,$folder,$mime,$size,$public,file_get_contents($file['tmp_name']),time()]);
                if ($app && $app['share_data']) StoragePolicy::attribute($db,$id,$app['slug']);
                return ['id'=>$id,'bytes'=>$size];
            });
        }
        $id=Fault::text($in['id'] ?? '',32);
        $args=[$id,...$params];
        if ($op==='link') {
            Fault::check($db->one("SELECT id FROM files WHERE id=? $where",$args),'not_found',404);
        } elseif ($op==='delete') {
            Fault::check($db->query("DELETE FROM files WHERE id=? $where",$args)->rowCount(),'not_found',404);
        } elseif ($op==='update') {
            Fault::check(is_bool($in['public'] ?? null));
            Fault::check($db->query("UPDATE files SET public=?,folder=? WHERE id=? $where",
                [(int)$in['public'],Fault::text($in['folder'] ?? '',120,true),...$args])->rowCount(),'not_found',404);
        } else throw new Fault('invalid_operation',400);
        return ['id'=>$id];
    }

    /**
     * Stores one private blob in the files table with the same quota rules as an upload (project quota, then the app's local pool).
     * Used by Feedback attachments (subject `fb:<ticket>`) and App backups (subject `bk:<account>`); never public. Returns the id.
     */
    public static function put(Store $db,string $subject,string $name,string $folder,string $mime,string $body,int $quota,?array $app): string
    {
        $size=strlen($body);
        $id=bin2hex(random_bytes(16));
        return $db->atomic(function () use ($db,$quota,$id,$subject,$name,$folder,$size,$mime,$body,$app) {
            StorageBudget::checkFree(dirname($db->path),$size);
            $used=(int)$db->one('SELECT coalesce(sum(bytes),0) n FROM files')['n'];
            Fault::check($used+$size<=$quota*1048576,'quota',409);
            if ($app) {
                $charged=$app['share_data']?StoragePolicy::localUsage($db,$app)['bytes']:$used;
                Fault::check($charged+$size<=$app['local_mb']*1048576,'quota',409);
            }
            $db->query('INSERT INTO files VALUES(?,?,?,?,?,?,0,CAST(? AS BLOB),?)',[$id,$subject,$name,$folder,$mime,$size,$body,time()]);
            if ($app && $app['share_data']) StoragePolicy::attribute($db,$id,$app['slug']);
            return $id;
        });
    }
}
