<?php
declare(strict_types=1);

final class LiteBBSQueueWorker
{
    public static function outbox(int $limit = 100): int
    {

        $processed = 0;
        $db = db();
        for ($i = 0; $i < $limit; $i++) {
            $lockAcquired = false;
            $db->beginTransaction();
            try {
                // Alternate ready and expired work so a busy queue cannot starve recovery.
                $ready = 'SELECT id,event_name,event_key,payload_json,attempts FROM outbox_events WHERE processed_at IS NULL AND lease_until IS NULL AND available_at<=UTC_TIMESTAMP(6) ORDER BY available_at,id LIMIT 1 FOR UPDATE SKIP LOCKED';
                $expired = 'SELECT id,event_name,event_key,payload_json,attempts FROM outbox_events WHERE processed_at IS NULL AND lease_until IS NOT NULL AND lease_until<=UTC_TIMESTAMP(6) AND available_at<=UTC_TIMESTAMP(6) ORDER BY lease_until,id LIMIT 1 FOR UPDATE SKIP LOCKED';
                $recoverFirst = $i % 2 === 0;
                $event = h($recoverFirst ? $expired : $ready)->fetch();
                if (!$event) $event = h($recoverFirst ? $ready : $expired)->fetch();
                if (!$event) { $db->rollBack(); break; }
                $id = (string)$event['id'];
                // Check the advisory lock before replacing an expired lease. The
                // previous worker can still finish while it holds this lock.
                $lockName = 'litebbs:outbox:'.$id;
                $lockResult = (string)h('SELECT GET_LOCK(?, 0)', [$lockName])->fetchColumn();
                if ($lockResult === '0') {
                    h('UPDATE outbox_events SET available_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 5 SECOND) WHERE id=?', [$id]);
                    $db->commit();
                    continue;
                }
                if ($lockResult !== '1') throw new RuntimeException('Could not acquire outbox advisory lock.');
                $lockAcquired = true;
                $leaseToken = bin2hex(random_bytes(32));
                // Long enough for the worker timeout; consumers must still make side effects idempotent.
                h('UPDATE outbox_events SET attempts=attempts+1,lease_token=?,lease_until=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 300 SECOND) WHERE id=?', [$leaseToken, $id]);
                $attempt = (int)$event['attempts'] + 1;
                $db->commit();
                try {
                    $name = (string)$event['event_name'];
                    $payload = json_decode((string)$event['payload_json'], true, 32, JSON_THROW_ON_ERROR);
                    if (!is_array($payload)) throw new RuntimeException('Outbox payload must be an object.');
                    extension_validate_async_event_payload($name, $payload);
                    $eventContext = ['outbox_event_key'=>(string)$event['event_key']];
                    $listeners = extension_event_listeners($name);
                    $checked = [];
                    foreach ($listeners as $entry) {
                        $plugin = $entry['plugin'];
                        if (isset($checked[$plugin])) continue;
                        $checked[$plugin] = true;
                        if (!extension_plugin_degraded($plugin, true)) continue;
                        // Wait out the health cooldown before invoking any listener.
                        // A cooldown is not a delivery attempt.
                        h('UPDATE outbox_events SET attempts=attempts-1,available_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 60 SECOND),lease_token=NULL,lease_until=NULL,last_error=? WHERE id=? AND lease_token=?', ['Plugin event '.$plugin.' deferred during health cooldown.', $id, $leaseToken]);
                        continue 2;
                    }
                    foreach ($listeners as $entry) {
                        try {
                            ($entry['listener'])($payload, $eventContext);
                        } catch (Throwable $listenerError) {
                            extension_plugin_failure($entry['plugin']);
                            throw new RuntimeException('Plugin event '.$entry['plugin'].' failed.', 0, $listenerError);
                        }
                    }
                    if (h("UPDATE outbox_events SET processed_at=UTC_TIMESTAMP(6),lease_token=NULL,lease_until=NULL,last_error='' WHERE id=? AND lease_token=?", [$id, $leaseToken])->rowCount() === 1) $processed++;
                } catch (Throwable $error) {
                    $message = text_slice($error->getMessage(), 0, 500);
                    if ($attempt >= 10) {
                        $db->beginTransaction();
                        if (h('UPDATE outbox_events SET processed_at=UTC_TIMESTAMP(6),lease_token=NULL,lease_until=NULL,last_error=? WHERE id=? AND lease_token=?', [$message, $id, $leaseToken])->rowCount() === 1) {
                            h('INSERT IGNORE INTO failed_outbox_events(event_id,event_name,event_key,payload_json,attempts,last_error,failed_at) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP(6))', [$id, $event['event_name'], $event['event_key'], $event['payload_json'], $attempt, $message]);
                        }
                        $db->commit();
                    } else {
                        h('UPDATE outbox_events SET available_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL LEAST(300,POW(2,attempts)) SECOND),lease_token=NULL,lease_until=NULL,last_error=? WHERE id=? AND lease_token=?', [$message, $id, $leaseToken]);
                    }
                    error_log('outbox event delivery failed: '.$message);
                }
            } catch (Throwable $error) {
                if ($db->inTransaction()) $db->rollBack();
                throw $error;
            } finally {
                if ($lockAcquired) h('SELECT RELEASE_LOCK(?)', [$lockName]);
            }
        }
        return $processed;
    }

    public static function notifications(int $limit = 1): int
    {

        $db=db();
        $batches=0;
        $limit=max(1,min(100,$limit));
        $recipientSource = topic_participants_available() ? 'topic_participants' : 'posts';
        $participantStatus = $recipientSource === 'posts' ? ' AND status="normal"' : '';
        $distinct = $recipientSource === 'posts' ? 'DISTINCT ' : '';
        $upperId = (int)h('SELECT COALESCE(MAX(id),0) FROM notification_outbox')->fetchColumn();
        while($batches<$limit){
            $invalidatedUsers=[];
            try{
                // Lock parent topics before their outbox rows, matching replies and
                // deletion. Holding an outbox row while waiting for its parent can
                // deadlock with an FK cascade or a reply's coalescing upsert.
                $event = false;
                $afterId = 0;
                do {
                    $candidates = h('SELECT id,topic_id FROM notification_outbox WHERE processed_at IS NULL AND id>? AND id<=? ORDER BY id LIMIT 32', [$afterId, $upperId])->fetchAll();
                    foreach ($candidates as $candidate) {
                        $afterId = (int)$candidate['id'];
                        // Missing notification keys must not retain gap locks across
                        // topics while parallel workers build their fan-out batches.
                        $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                        $db->beginTransaction();
                        if (h('SELECT id FROM topics WHERE id=? FOR UPDATE SKIP LOCKED', [(int)$candidate['topic_id']])->fetchColumn() === false) {
                            $db->rollBack();
                            continue;
                        }
                        $event = h('SELECT id,topic_id,post_id,actor_id,fanout_cursor FROM notification_outbox WHERE id=? AND processed_at IS NULL FOR UPDATE SKIP LOCKED', [(int)$candidate['id']])->fetch();
                        if ($event) break;
                        $db->rollBack();
                    }
                } while (!$event && count($candidates) === 32);
                if (!$event) break;
                $author = h('SELECT t.user_id FROM posts p JOIN topics t ON t.id=p.topic_id JOIN categories c ON c.id=t.category_id WHERE p.id=? AND p.topic_id=? AND p.status="normal" AND t.status="normal" AND c.is_visible=1 LOCK IN SHARE MODE', [(int)$event['post_id'], (int)$event['topic_id']])->fetchColumn();
                if ($author === false) { h('UPDATE notification_outbox SET processed_at=UTC_TIMESTAMP(6),pending_topic_id=NULL WHERE id=?', [(int)$event['id']]); $db->commit(); $batches++; continue; }
                h('UPDATE notification_outbox SET pending_topic_id=NULL WHERE id=?',[(int)$event['id']]);
                // Participants are maintained on writes, so a hot topic never rescans its posts.
                // The cursor is a user ID so batches remain deterministic across workers.
                $recipientFilter = ' WHERE topic_id=? AND user_id>? AND user_id NOT IN (?,?)';
                $args = [(int)$event['topic_id'], (int)$event['fanout_cursor'], (int)$event['actor_id'], (int)$author];
                $recipients = h('(SELECT user_id FROM topic_subscriptions'.$recipientFilter.' ORDER BY user_id LIMIT 501) UNION (SELECT '.$distinct.'user_id FROM '.$recipientSource.$recipientFilter.$participantStatus.' ORDER BY user_id LIMIT 501) ORDER BY user_id LIMIT 501', [...$args, ...$args])->fetchAll(PDO::FETCH_COLUMN);
                $hasMore=count($recipients)>500;
                if($hasMore)array_pop($recipients);
                if($recipients){
                    $tuples=implode(',',array_fill(0,count($recipients),'(?,?,?,?,?,UTC_TIMESTAMP(6))'));
                    $parameters=[];
                    foreach($recipients as $userId)array_push($parameters,(int)$userId,(int)$event['actor_id'],(int)$event['topic_id'],(int)$event['topic_id'],(int)$event['post_id']);
                    $marks=implode(',',array_fill(0,count($recipients),'?'));
                    $existing=array_flip(array_map('intval',h('SELECT user_id FROM notifications WHERE coalesce_topic_id=? AND kind="reply" AND read_at IS NULL AND user_id IN ('.$marks.') FOR UPDATE',array_merge([(int)$event['topic_id']],array_map('intval',$recipients)))->fetchAll(PDO::FETCH_COLUMN)));
                    h('INSERT INTO notifications(user_id,actor_id,topic_id,coalesce_topic_id,post_id,created_at) VALUES '.$tuples.' ON DUPLICATE KEY UPDATE actor_id=IF(VALUES(post_id)>post_id,VALUES(actor_id),actor_id),created_at=IF(VALUES(post_id)>post_id,VALUES(created_at),created_at),post_id=GREATEST(post_id,VALUES(post_id))',$parameters);
                    $created=array_values(array_filter(array_map('intval',$recipients),static fn(int $userId):bool=>!isset($existing[$userId])));
                    if($created){$createdMarks=implode(',',array_fill(0,count($created),'?'));$notificationEvents=[];foreach(h('SELECT id,user_id FROM notifications WHERE coalesce_topic_id=? AND kind="reply" AND read_at IS NULL AND user_id IN ('.$createdMarks.')',array_merge([(int)$event['topic_id']],$created))->fetchAll() as $notification)$notificationEvents[]=['notification_id'=>(int)$notification['id'],'recipient_id'=>(int)$notification['user_id'],'actor_id'=>(int)$event['actor_id'],'kind'=>'reply','topic_id'=>(int)$event['topic_id'],'post_id'=>(int)$event['post_id']];extension_enqueue_async_events('notification.created',$notificationEvents);}
                    $nextCursor=(int)end($recipients);
                    if($hasMore)h('UPDATE notification_outbox SET fanout_cursor=? WHERE id=?',[$nextCursor,(int)$event['id']]);
                }
                if(!$hasMore)h('UPDATE notification_outbox SET processed_at=UTC_TIMESTAMP(6) WHERE id=?',[(int)$event['id']]);
                $db->commit();
                foreach($recipients??[] as $userId)$invalidatedUsers[(int)$userId]=true;
                invalidate_user_caches(array_keys($invalidatedUsers),true);
                $batches++;
            }catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
        }
        return $batches;
    }

    public static function schedule(?int $timestamp=null): int
    {

        extension_runtime_load(null, 'tasks', 'registered');$timestamp=$timestamp??time();$scheduled=0;
        foreach(extension_registry()['tasks'] as $task){$every=(int)($task['every']??0);if($every<60)continue;$bucket=intdiv($timestamp,$every);$key=hash('sha256',$task['plugin'].'|'.$task['name'].'|schedule|'.$bucket);$json=json_encode($task['payload'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);$scheduled+=h('INSERT IGNORE INTO extension_jobs(plugin_name,task_name,idempotency_key,payload_json,available_at,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',[$task['plugin'],$task['name'],$key,$json])->rowCount();}
        return $scheduled;
    }

    public static function process(int $limit=100): int
    {

        extension_schedule_tasks();
        $done = 0;
        $db = db();
        for ($i = 0; $i < max(1, min(1000, $limit)); $i++) {
            $lockAcquired = false;
            $db->beginTransaction();
            try {
                // Reserve recovery turns even while new work keeps arriving.
                $ready = 'SELECT id,plugin_name,task_name,idempotency_key,payload_json,attempts FROM extension_jobs WHERE completed_at IS NULL AND lease_until IS NULL AND available_at<=UTC_TIMESTAMP(6) ORDER BY available_at,id LIMIT 1 FOR UPDATE SKIP LOCKED';
                $expired = 'SELECT id,plugin_name,task_name,idempotency_key,payload_json,attempts FROM extension_jobs WHERE completed_at IS NULL AND lease_until IS NOT NULL AND lease_until<=UTC_TIMESTAMP(6) AND available_at<=UTC_TIMESTAMP(6) ORDER BY lease_until,id LIMIT 1 FOR UPDATE SKIP LOCKED';
                $recoverFirst = $i % 2 === 0;
                $job = h($recoverFirst ? $expired : $ready)->fetch();
                if (!$job) $job = h($recoverFirst ? $ready : $expired)->fetch();
                if (!$job) { $db->commit(); break; }

                $id = (string)$job['id'];
                $key = (string)$job['idempotency_key'];
                // Namespace the lock within MySQL's 64-character limit. Acquire it
                // before replacing an expired lease that may still be in use.
                $prefix = 'litebbs:plugin-job:';
                $lockName = $prefix.substr(hash('sha256', $key), 0, 64 - strlen($prefix));
                $lockResult = (string)h('SELECT GET_LOCK(?, 0)', [$lockName])->fetchColumn();
                if ($lockResult === '0') {
                    h('UPDATE extension_jobs SET available_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 5 SECOND) WHERE id=?', [$id]);
                    $db->commit();
                    continue;
                }
                if ($lockResult !== '1') throw new RuntimeException('Could not acquire plugin job advisory lock.');
                $lockAcquired = true;

                $task = extension_registry()['tasks'][$job['plugin_name'].'.'.$job['task_name']] ?? null;
                if (!$task || !h('SELECT 1 FROM plugins WHERE name=? AND enabled=1', [$job['plugin_name']])->fetchColumn()) {
                    h('UPDATE extension_jobs SET completed_at=UTC_TIMESTAMP(6),lease_token=NULL,lease_until=NULL,last_error=? WHERE id=?', ['Task is not registered.', $id]);
                    $db->commit();
                    continue;
                }
                $token = bin2hex(random_bytes(32));
                h('UPDATE extension_jobs SET attempts=attempts+1,lease_token=?,lease_until=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL ? SECOND) WHERE id=?', [$token, $task['lease'], $id]);
                $attempt = (int)$job['attempts'] + 1;
                $db->commit();

                try {
                    $payload = json_decode((string)$job['payload_json'], true, 32, JSON_THROW_ON_ERROR);
                    ($task['handler'])($payload, $key, new PluginTaskContext((int)$id, $token, (int)$task['lease']));
                    if (h("UPDATE extension_jobs SET completed_at=UTC_TIMESTAMP(6),lease_token=NULL,lease_until=NULL,last_error='' WHERE id=? AND lease_token=?", [$id, $token])->rowCount() === 1) $done++;
                } catch (Throwable $error) {
                    $message = text_slice($error->getMessage(), 0, 500);
                    if ($attempt >= $task['retries']) {
                        $db->beginTransaction();
                        if (h('UPDATE extension_jobs SET completed_at=UTC_TIMESTAMP(6),lease_token=NULL,lease_until=NULL,last_error=? WHERE id=? AND lease_token=?', [$message, $id, $token])->rowCount() === 1) {
                            h('INSERT IGNORE INTO extension_job_failures(job_id,plugin_name,task_name,payload_json,attempts,last_error,failed_at) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP(6))', [$id, $job['plugin_name'], $job['task_name'], $job['payload_json'], $attempt, $message]);
                        }
                        $db->commit();
                    } else {
                        h('UPDATE extension_jobs SET available_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL LEAST(900,POW(2,attempts)) SECOND),lease_token=NULL,lease_until=NULL,last_error=? WHERE id=? AND lease_token=?', [$message, $id, $token]);
                    }
                }
            } catch (Throwable $error) {
                if ($db->inTransaction()) $db->rollBack();
                throw $error;
            } finally {
                if ($lockAcquired) h('SELECT RELEASE_LOCK(?)', [$lockName]);
            }
        }
        return $done;
    }

    public static function replay(int $failureId): void
    {

        $failure=h('SELECT * FROM extension_job_failures WHERE id=?',[$failureId])->fetch();if(!$failure)throw new RuntimeException('Failed job not found.');
        $key=hash('sha256','replay|'.$failure['job_id'].'|'.bin2hex(random_bytes(8)));h('INSERT INTO extension_jobs(plugin_name,task_name,idempotency_key,payload_json,available_at,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',[$failure['plugin_name'],$failure['task_name'],$key,$failure['payload_json']]);h('UPDATE extension_job_failures SET replayed_at=UTC_TIMESTAMP(6) WHERE id=?',[$failureId]);
    }
}
