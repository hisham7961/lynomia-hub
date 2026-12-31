exec(open('/tmp/w/fix1.py').read().split("sub('app/Support/Insights")[0])
sub('app/Support/Sources/Odoo/MirrorSync.php',[
("""                // تعثّر تطابقُ المستندات فبنودُها لا تُحذف قبلها: الرقمُ يُجمع منها
                $parent = ReadModels::spec($e)['parent'] ?? null;
                if ($parent !== null && ($out[$parent . '#ids']['status'] ?? 'done') === 'failed') continue;
                $stop = $this->record($e . '#ids', $out, fn (OdooSyncRun $run) => $this->sweep($e, $run));""",
"""                // رُفض تطابقُ المستندات فبنودُها تعود ولا تُحذف: الرقمُ يُجمع منها
                $parent = ReadModels::spec($e)['parent'] ?? null;
                $keepAll = $parent !== null && ($out[$parent . '#ids']['status'] ?? 'done') === 'failed';
                $stop = $this->record($e . '#ids', $out, fn (OdooSyncRun $run) => $this->sweep($e, $run, $keepAll));"""),
("private function sweep(string $entity, OdooSyncRun $run): bool","private function sweep(string $entity, OdooSyncRun $run, bool $keepAll = false): bool"),
("$gone = $alive->keys()->reject(fn ($id) => isset($there[$id]))->values()->all();","$gone = $keepAll ? [] : $alive->keys()->reject(fn ($id) => isset($there[$id]))->values()->all();"),
])
