# Alerta interno de cadastro público (opcional)

O módulo nasce desligado na configuração e pausado no banco. Não altera a classificação experimental do starter. Só a action de cadastro público do Fortify registra eventos; factories, seeds, criação administrativa e usuários existentes não são inscritos. Growth e GA4 não participam desse fluxo.

## Ativação

1. Execute as migrations. A instalação padrão não exige SMTP nem worker para cadastrar usuários.
2. Configure `REGISTRATION_ALERTS_ENABLED=true` e `REGISTRATION_ALERTS_RECIPIENT` com o endereço interno aprovado. Não há fallback para o contato público.
3. Configure `MAIL_MAILER=smtp`, host, porta, credenciais, remetente e TLS conforme o provedor. O timeout deve ser numérico e finito, com `1 <= timeout < 30` segundos (padrão `MAIL_TIMEOUT=20`). O valor efetivo de `MAIL_URL` tem precedência; sufixos como `timeout=20s` são inválidos, e frações como `29.9` são preservadas. Reset de senha continua usando o mailer padrão; o timeout SMTP é explícito e compartilhado.
4. Use `QUEUE_CONNECTION=database`, driver `database` e `30 < DB_QUEUE_RETRY_AFTER < 300` (padrão: 90). `sync`, `log` e `array` não são alternativas de entrega para o módulo habilitado. Falhas de configuração impedem novas pendências, sem quebrar cadastro/login; o log contém apenas um código de diagnóstico.
5. Recrie o cache de configuração e reinicie processos conforme o deploy. Confirme worker supervisionado e conectividade SMTP em ambiente controlado antes de habilitar produção. A validação local não comprova esses serviços.
6. Execute `php artisan registration-alerts status` e `php artisan registration-alerts enable`. Habilitar permite novos cadastros e **não** despacha pendências anteriores.

Consuma a conexão **database** e a fila configurada em `DB_QUEUE` (padrão `default`):

```bash
php artisan queue:work database --queue=default --sleep=3 --tries=3 --timeout=30 --max-time=3600
```

Se alterar `DB_QUEUE`, altere também `--queue` no worker. O desenvolvimento existente consome a fila padrão da conexão; para outra fila, use o comando explícito acima. Em produção, use systemd, Supervisor ou equivalente, com reinício automático, monitoração e tempo de parada suficiente para o job terminar. O timeout do job é 30s, menor que `retry_after`; a reserva persistente dura 300s. A execução precisa de suporte a timeout do worker (PHP com PCNTL em Linux); não use workers sem limite de execução em produção. Após deploy, execute `php artisan queue:restart` e confirme que o supervisor iniciou processos com a nova configuração.

## Persistência, entrega e concorrência

`CreateNewUser` preserva validação, normalização e hash, e grava usuário e pendência na mesma transação/conexão padrão. Falha nessa persistência provoca rollback. Não emite `Registered`: o controller instalado do Fortify faz isso uma vez, autentica, regenera a sessão e responde. “Cadastro concluído” significa persistência confirmada; o alerta não comprova recebimento do redirect nem verificação do endereço.

- `registration_alert_control`: uma linha inicialmente pausada, com habilitação e geração de reservas.
- `registration_alerts`: `user_id` único com exclusão em cascata, instante UTC original e estado `pending`, `queued`, `sending`, `sent` ou `failed`. Não armazena nome, e-mail, IP, formulário nem destinatário. Exclusão de conta remove também esse histórico.
- O job contém somente o ID da pendência e o UUID da reserva. O destinatário é o vigente no processamento. O texto em português contém produto de `app_settings.public_name`, “Novo cadastro”, ID interno e instante original convertido para `app.timezone`, com identificação do fuso. Não há links nem dados do formulário.
- Após commit, o dispatcher reserva e enfileira. Uma exceção de enfileiramento é contida e registrada sem detalhes sensíveis; o cadastro/login persistido continua. Como o push pode ter sido aceito antes da exceção, a reserva é mantida até vencer para evitar corrida com esse job.
- Claim, pausa e início de entrega obtêm primeiro o mesmo bloqueio de escrita no controle, dentro de transação. A escrita condicional da pendência protege UUID, geração, estado e vencimento. Não se presume exclusão por `lockForUpdate()` no SQLite. A transação termina antes de acessar SMTP. Disputa com `database locked` no dispatcher conserva a pendência; tente recuperar novamente depois que o escritor liberar o banco. Erros de banco na persistência do cadastro continuam sendo erros reais, com rollback.
- Somente um job reclama uma reserva para `sending`. Duplicados não enviam. Recuperação troca o UUID e invalida jobs/falhas tardias anteriores. Um envio em andamento mantém sua reserva durante uma pausa; a recuperação espera o vencimento antes de reclamá-lo.

Há até três tentativas de transporte, com backoff de 30s e 60s. Exceções SMTP são substituídas por diagnóstico sem destinatário/credenciais em `failed_jobs`; timeout definitivo marca falha. Se o processo morrer sem callback, a reserva vencida permite recuperação manual. Após aceitação SMTP e antes da gravação de `sent`, uma falha pode causar **duplicação** numa recuperação. Uma falha após aceitação SMTP também pode provocar duplicação num retry. Unicidade do evento lógico não equivale a entrega exatamente uma vez. Recuperar pressupõe que processos antigos respeitam os timeouts ou foram parados; uma reserva expirada não interrompe um processo externo preso.

## Inspeção e recuperação

```bash
php artisan registration-alerts status
php artisan queue:failed
php artisan registration-alerts recover
# Somente após investigar e corrigir a causa da falha definitiva:
php artisan registration-alerts recover --retry-failed
```

`status` mostra permissão/configuração, pausa operacional, quantidade e evento mais antigo por estado. Acompanhe rotineiramente esse comando, `failed_jobs`, disponibilidade do worker e códigos `registration_alert.*` nos logs. Pendências `pending` e reservas expiradas não podem ficar esquecidas. Não existe scheduler de recuperação nesta versão. Cadastros feitos enquanto desligado, pausado ou com configuração incompleta não deixam pendência e nunca são reconstruídos.

`recover` reclama apenas pendências elegíveis; reservas ativas e eventos enviados são ignorados. Uma falha definitiva exige `--retry-failed`; prefira este comando a `queue:retry`, pois ele gera uma nova reserva. Jobs antigos eventualmente republicados não podem afetar a reserva atual. Com banco bloqueado ou falha de push, o resumo informa somente quantas reservas foram enfileiradas; consulte também estados/logs e repita depois do vencimento quando necessário.

## Pausa, retomada e troca de destinatário

1. Execute `php artisan registration-alerts pause`. Isso bloqueia novos eventos e invalida jobs ainda não iniciados, incrementando a geração persistente.
2. Para pausa completa, pare o worker de forma graciosa e aguarde processos/envios em andamento terminarem. SMTP já iniciado ou usuário excluído durante um envio ainda pode resultar em entrega.
3. Para trocar destinatário, altere a configuração, recrie o cache e reinicie os workers enquanto o controle permanece pausado.
4. Execute `enable`. Pendências antigas ficam preservadas, sem envio automático.
5. Inspecione `status` e execute `recover` explicitamente. Pendências seguem para o destinatário interno atual. Envios anteriormente iniciados só podem ser reclamados após vencer sua reserva.

Desligar apenas `REGISTRATION_ALERTS_ENABLED` é bloqueio emergencial; exige renovar todos os processos que carregaram a configuração. Alterar `.env` não pausa imediatamente workers existentes. **Antes de reativar, execute a pausa persistente** para invalidar reservas antigas. Não altere o controle diretamente no banco.

## Rollback e remoção

Pause, pare e aguarde os workers antes de voltar a um release sem este módulo. Preserve as tabelas para retomada controlada ou decida explicitamente o descarte das pendências/histórico conforme a retenção do produto. Não reverta migrations que contenham outros dados. Limpe somente jobs deste módulo após encerrar todos os consumidores, se necessário; não esvazie filas compartilhadas indiscriminadamente.

Para remover do produto derivado: retire a dependência e chamada de `RegisterAlert` em `CreateNewUser` (a transação pode permanecer), serviços `app/Services/RegistrationAlerts`, comando, job, mailable, view, config e suas variáveis/testes/docs; não há bindings específicos. Remova as duas tabelas por migration explícita depois de decidir o destino dos dados, e retire a migration original somente em um produto ainda não instalado. Apagar só as classes deixaria o cadastro quebrado. O timeout SMTP compartilhado pode ser mantido ou revisado junto do reset de senha.

## Evidências automatizadas e limites operacionais

Os testes de integração usam commits/rollbacks reais, rota HTTP do Fortify, transporte simulado, unicidade SQLite, invalidação, falhas e políticas de exclusão/destinatário. Os testes de concorrência usam processos PHP independentes sobre um arquivo SQLite temporário e comprovam um claim/entrega simulada, além de `database locked`. Também executam três tentativas pelo worker database real, verificando falha definitiva e diagnóstico sanitizado em `failed_jobs`. Não enviam e-mails reais. A suíte existente de reset de senha permanece como regressão; o teste de transporte SMTP confere o timeout sem conectar ao provedor.

Antes de produção, validar no ambiente do produto: recebimento SMTP, TLS/credenciais, supervisão/PCNTL, consumo da fila correta, reinício após deploy, inspeção recorrente, pausa completa e procedimento de recuperação. Essas validações não foram realizadas pelo CI e a implementação não habilita produção.
