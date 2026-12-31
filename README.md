# Flow ABA Exam Prep — Laravel

Preparação independente para o exame RBT® (Registered Behavior Technician) do BACB®, construída em Laravel 12 para rodar em nuvem. É a versão de servidor do protótipo **Flow ABA Exam Prep (prototype)**: mesma experiência para o candidato, mesmos 24 itens e as mesmas cinco línguas, agora com as garantias que o protótipo listava como “impossíveis de testar no navegador”.

> RBT® e BACB® são marcas registradas do Behavior Analyst Certification Board, Inc. Este app não é afiliado, endossado nem aprovado pelo BACB. Os itens são originais, não são itens oficiais do exame.

## Do protótipo para o Laravel

| No protótipo (localStorage) | Neste projeto |
|---|---|
| Gabarito e justificativas no código-fonte da página | `Grader` corrige no servidor; `key` é atributo oculto do modelo e só chega à página depois da correção |
| `grade()` separada da renderização | `App\Services\Grader` |
| Ordem das opções embaralhada por item | `OptionOrder`, semeada por sessão + item e gravada em `session_items.option_order` |
| Log local no formato da tabela `responses` | Tabela `responses` append-only: `learner_id`, `item_id`, `item_version`, `selected_option` (rótulo canônico), `is_correct`, `option_order_key`, `response_time_ms` |
| `user_id` pseudônimo no dispositivo | `learners` com UUID em cookie criptografado; sem nome, e-mail ou analytics |
| “Limpar meus dados” | Apaga learner, sessões e respostas (cascade) e o cookie |
| Release gates, versionamento, importação transacional, RLS: “não testáveis” | Fluxo de status com papéis, Gate 0 por variável de ambiente, versão por hash de conteúdo, importação tudo-ou-nada, posse de sessão verificada em cada rota |
| Banner “Team test view” | Staff logado vê rascunhos com o banner; respostas marcadas `is_staff_test` |
| Cronômetro no navegador | `ends_at` no servidor; o contador da página é só exibição |

O visual (paleta teal/dourado, Atkinson Hyperlegible, o “rio” de domínios A–F) foi portado do protótipo para `public/css/app.css`, com tema claro/escuro. Tudo funciona sem JavaScript; `public/js/app.js` só melhora a experiência.

## Estrutura

```
app/
  Enums/ItemStatus.php        draft → bcba_review → fairness_review → approved → released → retired
  Services/Grader.php         correção no servidor
  Services/OptionOrder.php    embaralhamento determinístico
  Enums/LanguageStatus.php    draft → in_language_review → approved; stale só é definido pelo sistema
  Services/ItemImporter.php   importação transacional: masters en-US, registos de língua, versões e stale
  Services/LanguageReview.php decisão do revisor de língua (nunca sobrescrita por importação)
  Services/PilotEvidence.php  números a registar como evidência depois de cada passo
  Services/ItemWorkflow.php   transições de status com papel e Gate 0
  Services/PracticeService.php modos por domínio e cronometrado, resumo por domínio
  Http/Controllers/           candidato (onboarding, home, prática, sobre) e Staff/ (login, revisão, notas)
database/data/items.json      banco de itens dos domínios A–E (masters + registos de língua)
database/data/ethics_pilot/   Ethics Pilot (domínio F), todas as línguas: um ficheiro por passo (3 a 6)
database/data/domain_b_batch1/ Domínio B, lote 1, todas as línguas: terminologia (passo 1), masters (2), traduções (3)
database/data/terminology/    dicionário de terminologia ABA v1.0, um ficheiro por pacote (en-US, pt-BR, es-419, uk-UA + ru-UA)
database/data/taxonomy.json   domínios A–F e as 43 tarefas com rótulos internos (official_wording fica NULL, IP hold)
lang/{en-US,pt-BR,es-419,uk-UA,ru-UA}/  textos da interface (uk-UA e ru-UA: rascunho, aguardando revisão nativa)
```

## Rodar localmente

Requer PHP 8.2+ e Composer.

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed            # taxonomia, terminologia, banco A–E e os passos 3 a 6 do Ethics Pilot
php artisan staff:create voce@exemplo.com --name="Seu Nome" --role=admin
php artisan serve
```

Abra `http://localhost:8000`. Como candidato você verá “Ainda não há itens de prática”, porque nada foi liberado. Entre em `/staff/login` para usar a visão de teste com todos os rascunhos.

Testes: `php artisan test` (cobrem gabarito oculto, correção, posse de sessão, cronômetro no servidor, limpeza de dados, gates, importação, passos do Ethics Pilot, terminologia, cabeçalhos de cache, Turnstile e o papel só de leitura).

Com Docker e Postgres: `APP_KEY=$(php artisan key:generate --show) docker compose up --build`.

## Conteúdo e revisão

O conteúdo dos itens vive no repositório (`database/data/items.json` e `database/data/ethics_pilot/`); o status de revisão vive no banco.

```bash
php artisan items:import --dry-run   # valida sem gravar
php artisan items:import             # banco A–E; masters alterados ganham nova revisão e voltam para draft
php artisan pilot:import --step=3    # um passo do Ethics Pilot (3, 4, 5 ou 6), seguido da evidência
php artisan pilot:import --batch=domain-b --step=1   # um passo do Domínio B, lote 1 (1, 2 ou 3)
php artisan pilot:evidence           # só leitura: locales, contagens, master_version, status de língua
php artisan items:retire --prototypes --by=admin@... --note="..." --dry-run   # retira os 10 itens de protótipo (A-01 a E-02)
php artisan pilot:evidence --batch=domain-b   # o mesmo, só com os itens do lote
php artisan terms:import --dry-run   # valida o dicionário de terminologia sem gravar
php artisan terms:import             # importa; mudar um termo aprovado exige nova dictionary_version
```

Cada passo de revisão exige um papel (`staff:create --role=...`):

| De → para | Quem |
|---|---|
| draft → bcba_review | qualquer staff |
| bcba_review → fairness_review | `bcba_reviewer` ou `bcba_ip_reviewer` |
| fairness_review → approved | `fairness_reviewer` |
| approved → released | `admin`, e só com `EXAMPREP_RELEASE_GATE_OPEN=true` (Gate 0) |
| qualquer revisão → draft | revisor, com nota obrigatória |
| qualquer status → retired | `admin`, com nota obrigatória (botão "Retire item" ou `items:retire`) |
| approved → released exige ainda | IP clearance `cleared` e aprovação de equidade, **ambos no master atual** |

Há também o papel **`viewer`** (só leitura): vê a lista de itens, estados, versões, histórico e a pré-visualização dos ecrãs do candidato em qualquer idioma (`/staff/items/{código}/preview`). Não pode mudar estados, importar, apagar nem ver o log de respostas, e não consegue criar dados no lado do candidato. A pré-visualização não grava nada. O papel `tester` continua podendo enviar rascunhos para revisão BCBA; para acesso realmente só de leitura use `viewer`.

```bash
php artisan staff:create leitor@exemplo.com --name="Leitor" --role=viewer --generate-password
php artisan staff:remove leitor@exemplo.com   # revoga o acesso e encerra as sessões
```

Para tirar o acesso **sem apagar a conta nem o histórico**, desative-a. Uma conta desativada não entra, não age (no ecrã nem por comando) e perde as sessões abertas. Os registos, nomes e ligações ficam como estão. Cada desativação e reativação fica num registo que não se edita (`staff_access_changes`), com o motivo, quem a fez e quando, e o `staff:list` mostra o acesso de cada conta e esse registo. Só um admin ativo, com nome de pessoa, o faz, e nunca à própria conta.

```bash
php artisan staff:deactivate bcba@exemplo.com fairness@exemplo.com --by=admin.pessoal@exemplo.com --reason="..." --dry-run
php artisan staff:deactivate bcba@exemplo.com fairness@exemplo.com --by=admin.pessoal@exemplo.com --reason="..."
php artisan staff:reactivate fairness@exemplo.com --by=admin.pessoal@exemplo.com --reason="..."
```

O papel **`bcba_ip_reviewer`** é a conta individual de quem faz a revisão BCBA e também as decisões de IP (Americo Silva). Tem só essas duas permissões: o passo BCBA e registar, anular e anotar entradas de IP clearance. Não faz revisão de equidade nem de língua, nem exporta, liberta, retira ou corrige masters.

```bash
php artisan staff:create a.silva@exemplo.com --name="Americo Silva" --role=bcba_ip_reviewer --generate-password
```

O papel **`ip_clearance`** faz só as ações de IP clearance (registar, anular e anotar entradas), com as mesmas exigências do admin: a Autorização de IP clearance assinada (`EXAMPREP_IP_AUTHORIZATION_SIGNED`) e um nome de pessoa na conta. Não envia itens para revisão, não os devolve a draft, não faz nenhum passo de revisão, nem exporta, liberta ou retira.

```bash
php artisan staff:create ip@exemplo.com --name="Nome Apelido" --role=ip_clearance --generate-password
```

Uma conta **`language_reviewer`** pode ficar limitada a alguns idiomas com `--locales`. Sem lista, revê todos os idiomas, como antes. Com lista, só vê o formulário de revisão desses idiomas e a revisão de outro idioma é recusada. Correr `staff:create` de novo sem `--locales` mantém a lista. O `staff:list` mostra os idiomas de cada revisor.

```bash
php artisan staff:create y.lobas@exemplo.com --name="Yevheniia Lobas" --role=language_reviewer --locales=uk-UA,ru-UA --generate-password
```

O revisor aprova a versão que leu: se o item mudar enquanto a página está aberta, a aprovação é recusada.

### Locales

O conjunto de locales é exatamente `en-US`, `pt-BR`, `es-419`, `uk-UA`, `ru-UA` (congelado no Gate 0), em todo o sistema: conteúdo, candidatos, terminologia e pastas `lang/`. Os rótulos do menu (EN, PT, ES, УКР, РУС) são só de exibição. A migration `migrate_locale_codes` renomeia os códigos antigos no lugar (`en`, `pt`, `es`, `es-LATAM`, `uk`, `ru-RU`) sem criar nem apagar linhas.

### Masters e registos de língua

- O master é o texto `en-US`. `master_version` vem do ficheiro de importação. Gabarito, tarefa, citações e os outros campos do master nunca vêm das linhas de língua.
- Um registo de língua é `item_code + locale + version` (chave natural) e guarda `source_master_version`, a versão do master de que foi feito.
- Quando `master_version` sobe, os registos de língua feitos de uma versão anterior passam a `stale` sozinhos. Um registo `stale` não é mostrado ao candidato: aparece o inglês com a nota de tradução pendente.
- `language_status`: `draft`, `in_language_review`, `approved`, `stale`. `stale` só é definido pelo sistema.
- Um texto `approved` nunca é alterado no lugar: entra como nova versão e a anterior fica como histórico.
- Uma importação nunca sobrescreve um status definido por um revisor (`language_reviewer`), nunca define um status de master diferente de `draft` e nunca mexe em campos de revisão, liberação ou BCBA.
- Repetir um passo não cria duplicados, e repetir um passo antigo não desfaz um mais recente.

### Ethics Pilot: importar por fase e passo

Fonte: `Flow_ExamPrep_Ethics_Import_All_Locales_v2.xlsx` (Ethics Pilot v3.8, Checklist v1.7). Nunca importar tudo de uma vez em staging: os testes de `stale` e de versão só provam alguma coisa se o sistema marcar os registos entre passos. Depois de cada passo, guardar a saída de `pilot:evidence` como evidência.

| Fase | Passo | Como corre | Resultado esperado |
|---|---|---|---|
| 1 | 1 | deploy (`migrate`) | Locales exatamente os cinco; contagens iguais antes e depois |
| 1 | 2 | deploy (`TaxonomySeeder`, `terms:import`) | 43 tarefas, 50 termos, sem duplicados |
| 1 | 3 | `pilot:import --step=3` | 14 masters; `master_version` 2 em F-02-001, F-03-001, F-07-001 |
| 1 | 4 | `pilot:import --step=4` | 56 registos de língua, nenhum `stale` |
| 2 | 5 | `pilot:import --step=5` | `master_version` 3 em F-02-001; 2 em F-05-002 e F-10-001; 12 registos passam a `stale` |
| 2 | 6 | `pilot:import --step=6` | Nenhum registo atual `stale`; pt-BR e es-419 `draft`; uk-UA e ru-UA versão 2 `approved` (Yevheniia Lobas) |

### Domínio A, lotes 1 e 2

Passo 2 (10 masters em inglês) veio da v1 de `Flow_ExamPrep_DomainA_Import_All_Locales_v1.xlsx` e já está no staging (2026-12-02): **não o volte a correr**. Os passos 1 e 3 vêm da v2 (`..._v2.xlsx`, 2026-12-04), com as revisões de língua assinadas.

```bash
php artisan pilot:import --batch=domain-a --step=1   # terminologia: 160 + 125 = 285 registos, 0 duplicados
php artisan pilot:import --batch=domain-a --step=3   # 40 registos de língua aprovados, 0 stale; 201 + 40 = 241
```

Depois dos passos 1 e 3, a correção da opção C de A-05-001 em uk-UA e ru-UA (`Flow_ExamPrep_DomainA_A-05-001_ukUA_ruUA_Correction_Import_v1.xlsx`):

```bash
php artisan pilot:import --batch=domain-a-a05-correction-v1 --step=1 --dry-run
php artisan pilot:import --batch=domain-a-a05-correction-v1 --step=1   # 2 novas versões; 241 + 2 = 243
php artisan pilot:evidence --batch=domain-a --records                   # 40 registos atuais do Domínio A, 0 stale
```

A correção confirma primeiro que o texto atual da opção C é exatamente o da v2; se não for, nada muda. O master em inglês (`master_version` 1, chave C) e as outras línguas ficam iguais.

### Equidade dos Domínios F, A e B (Yamile Diaz Yut, 2026-11-26)

Transcritas do pacote assinado `Flow_ExamPrep_Fairness_Review_Packet_Yamile_FILLABLE.pdf` (`database/data/fairness_f_a_b_v1/step-1.json`): 32 itens (F 14, A 10, B 8), Approve em todos, as 6 verificações OK em todos.

```bash
php artisan pilot:import --batch=fairness-f-a-b-v1 --step=1 --dry-run
php artisan pilot:import --batch=fairness-f-a-b-v1 --step=1
```

Como o pacote imprime o texto, o comando compara cada item com o inglês que está no staging (pergunta, tamanho das 4 opções e chave); se um não bater, nada é gravado. Não muda o status dos itens.

**Ligação ao master (revisão proporcional).** Cada decisão fica ligada ao master do staging sobre o qual foi verificada: `master_version`, revisão do conteúdo e hash do conteúdo. A versão do pacote (v2, v3, v3.1) fica guardada à parte, como etiqueta do autor. Uma decisão só cobre o item enquanto o master for o mesmo. Se um master mudar, essa decisão fica como histórico, o item aparece como "Fairness review needed" na página do item e em `pilot:evidence`, e só esse item volta à revisão de equidade; os outros mantêm a sua decisão. Voltar a correr um pacote antigo não aprova o texto novo: o texto deixa de bater e nada é gravado.

### Domínio C, lote 1

Fonte: `Flow_ExamPrep_DomainC_Import_All_Locales_v1.xlsx` (2026-12-08).

```bash
php artisan migrate                                             # registos de língua só com explicações (Mirror Mode)
php artisan pilot:import --batch=domain-c --step=2              # 11 masters: 42 + 11 = 53 itens; 243 + 11 = 254 registos; chaves A2 B3 C3 D3
php artisan pilot:import --batch=domain-c --step=3              # 44 registos de língua, todos aprovados, 0 stale: 254 + 44 = 298; 43 por língua
php artisan items:retire C-01 C-02 --by=admin@... --note="..."  # passo 4: retirar, não apagar (já retirados se correu items:retire --prototypes)
php artisan pilot:import --batch=domain-c-fairness-v1 --step=1  # passo 5: 11 decisões da Yamile, ligadas ao master atual
```

**Mirror Mode (só explicações).** No passo 3 a pergunta e as opções ficam em branco de propósito: o domínio C traduz só as explicações (Plano v1.2). O importador aceita um registo de língua com pergunta e as quatro opções todas em branco, e nunca as preenche com inglês; um registo com só algumas em branco é recusado. O candidato vê a pergunta e as opções em inglês e as explicações na sua língua, sem a nota de tradução pendente. Uma correção a um registo destes só pode mudar explicações. Se o master mudar, o registo fica stale como os outros e mostra-se o inglês todo.

Não registar IP clearance nestes itens até chegar o registo de itens.

### Domínio C: decisões de equidade (Yamile Diaz Yut)

Transcritas dos 3 pacotes assinados (`database/data/domain_c_fairness_v1/step-1.json`): ronda 1 sobre os 11 itens em v1.1 (6 Approve, 5 Revise), ronda 2 sobre C-03, C-04, C-06, C-07 e C-10 em v1.2 (3 Approve, 2 Revise), ronda 3 sobre C-03 e C-10 em v1.3 (2 Approve). Decisão final: Approve nos 11.

```bash
php artisan pilot:import --batch=domain-c-fairness-v1 --step=1 --dry-run
php artisan pilot:import --batch=domain-c-fairness-v1 --step=1
```

Só corre **depois** da importação dos itens do Domínio C. Confirma que a versão inglesa de cada item no staging é a da última decisão (v1.1, v1.2 ou v1.3, e o fingerprint quando o pacote o imprime); se não for, nada é gravado. Cada decisão fica na tabela `fairness_reviews` (ronda, versão, as 6 verificações, decisão, nota, revisora, data, pacote) e aparece na página do item. Não muda o status do item: a passagem a `approved` continua a seguir a revisão BCBA e o fluxo normal.

### Correções e aprovações pt-BR v1

Fonte: `Flow_ExamPrep_ptBR_Corrections_and_Approvals_Import_v1.xlsx` (2026-11-27). Um passo:

```bash
php artisan pilot:import --batch=ptbr-corrections-v1 --step=1 --dry-run
php artisan pilot:import --batch=ptbr-corrections-v1 --step=1
```

- 5 campos em 3 registos pt-BR (B-02-001, F-04-001, F-08-003) entram como **nova versão** (v2); a v1 fica no histórico. Antes de mudar, o texto atual de cada campo tem de ser exatamente o da coluna "Current text" (após Unicode NFC); se algum não bater, nada é alterado.
- 28 aprovações documentadas pt-BR e es-419 dos 14 itens de Ética (Americo Silva). Uma decisão tomada por um revisor de língua no staging nunca é sobreposta.
- Nunca escreve nos masters en-US, nos registos uk-UA e ru-UA, nem na tabela de itens (chaves, ordem das opções, campos BCBA e de liberação). O comando confirma isso no fim.
- Um status vindo deste ficheiro fica marcado (`status_source`) e uma reimportação de um passo anterior não o desfaz.

### IP clearance (admin, ip_clearance ou bcba_ip_reviewer)

Todos os itens nascem com `ip_clearance: pending`, e nenhuma importação o altera. Só um admin ou uma conta `ip_clearance` ou `bcba_ip_reviewer` regista a decisão (`cleared` ou `not_cleared`), com a referência do documento em que se baseia, no botão da página do item ou em lote:

```bash
php artisan items:ip-clearance F-01-001 A-01-001 B-01-001 ... --by=admin@exemplo.com --reference="..." --dry-run
php artisan items:ip-clearance F-01-001 A-01-001 B-01-001 ... --by=admin@exemplo.com --reference="..."
```

Cada decisão fica ligada ao master atual (como a equidade) e nunca é alterada: uma nova decisão é uma nova linha. Se o texto de um master mudar, só esse item volta a `pending`. A liberação (`approved → released`) exige, além do gate aberto, IP `cleared` e equidade aprovada no master atual. Registar a IP clearance não muda o status do item.

**Exportação para a revisão de PI** (deixa de fora os itens retirados). Um admin usa o botão "Download CSV" no bloco "Export for IP review" da lista de itens (`/staff/items`), escolhendo os domínios; os outros papéis não veem o botão e recebem 403. Cada exportação, pelo botão ou pelo comando, fica registada em `ip_review_exports` (quem, quando, domínios, n.º de itens, sha256 do ficheiro) e as 5 últimas aparecem por baixo do botão. Pela linha de comandos:

```bash
php artisan items:export-ip --by=admin@exemplo.com  # escreve storage/app/exports/ip-review-<data>.csv (F, A, B, C)
php artisan items:export-ip --by=admin@exemplo.com --stdout > ip.csv  # ou imprime o CSV
```

Uma linha por item: texto inglês (pergunta, opções, chave, explicações), fontes, estado de equidade e de PI no master atual e dois hashes. `content_hash` é o hash que o staging guarda e ao qual as decisões de PI e equidade ficam ligadas; o comando confirma que bate com o texto guardado. `text_sha256` é o sha256 da pergunta, das 4 opções e das 4 explicações, uma por linha, e pode ser recalculado por quem recebe o ficheiro (no Domínio C é o "content hash" das notas do ficheiro de importação).

Itens cujo texto inglês não mudou desde o banco de outubro (caso do F-04-001) guardavam o `content_hash` calculado pelo importador original, com outra fórmula; o texto é o mesmo. A migração `repair_legacy_content_hashes` passa esses hashes, e as decisões de PI e equidade ligadas a eles, para a fórmula atual, só quando prova que o valor guardado é a fórmula antiga aplicada ao texto atual. Qualquer outra diferença fica por rever e é indicada na saída da migração.

Uma entrada registada por engano (por exemplo, um teste num item real) **anula-se**, não se apaga nem se troca por `not_cleared`: fica no histórico marcada como VOID, com quem anulou, quando e porquê, e deixa de contar como decisão. O item volta à última decisão válida no master atual, ou a `pending`. Só admin, com motivo obrigatório, no botão "Void entry" da página do item ou:

```bash
php artisan items:ip-clearance-void C-01-001 --by=admin@exemplo.com --reason="..." --dry-run
php artisan items:ip-clearance-void C-01-001 --by=admin@exemplo.com --reason="..."
```

Uma entrada e a sua anulação nunca se reescrevem: o nome em "By", a decisão e o motivo da anulação ficam como foram registados (a base de dados recusa a alteração). Para explicar uma entrada (por exemplo, quem pediu a anulação e onde), um admin com nome de pessoa acrescenta uma **nota de correção**. A nota fica ao lado da entrada, na página do item e em `items:ip-history`, com quem a escreveu e quando, e também não se altera nem se apaga. Não é uma decisão de PI. Os números das entradas são os de `items:ip-history`:

```bash
php artisan items:ip-clearance-note 1-11 --by=admin@exemplo.com --note="..." --dry-run
php artisan items:ip-clearance-note 1-11 --by=admin@exemplo.com --note="..."
```

#### Quem decidiu e quem registou (Autorização de IP v5)

Cada entrada de PI guarda as duas coisas em separado: **decided by** é quem tomou a decisão (por exemplo Americo Silva, com o documento assinado) e **recorded by** é a conta que a registou. Quando são pessoas diferentes, a entrada mostra "recorded by Rômulo Oliveira (authorized by Americo Silva)". No formulário há o campo "Decided by"; na consola, `--decided-by`:

```bash
php artisan items:ip-clearance B-03-002 --by=romulo@exemplo.com --decided-by="Americo Silva" --reference="..."
```

Registos feitos antes desta separação (entradas de PI, notas de correção, carry-overs de equidade) não se reescrevem. Acrescenta-se uma **nota de registo** que diz quem os registou de facto e quem autorizou; o registo fica como estava, e a nota também não se altera nem se apaga. Aparece na página do item, em `items:ip-history`, em `pilot:evidence` e na exportação de PI:

```bash
php artisan staff:list                                   # contas: e-mail, nome, papel (só leitura)
php artisan records:recorded-by ip-entry 1-11 --recorded-by="Rômulo Oliveira" --authorized-by="Americo Silva" --by=romulo@exemplo.com --dry-run
php artisan records:recorded-by ip-note 1-11 --recorded-by="..." --by=... --dry-run
php artisan records:recorded-by carry-over B-02-002 B-03-003 --recorded-by="..." --authorized-by="..." --by=... --dry-run
```


#### Só nomes de pessoas nos registos novos

Nenhum registo novo guarda "Admin", um papel ou "console". Um nome conta como nome de pessoa quando tem pelo menos duas palavras, não é um e-mail e não contém uma palavra de papel em inglês ou português (admin, administrador, reviewer, revisor, equidade, leitor, test, teste, staff, user, console, …). Credenciais depois do nome ("Americo Silva, MS, BCBA, IBA") são aceites. A regra vale para:

- decisões e anulações de PI, notas de correção, notas de registo, citações de carry-overs (já valia);
- mudanças de estado (avançar, aprovar, voltar a rascunho, retirar, libertar) e revisões de idioma: a conta tem de ter nome de pessoa;
- exportação de PI: `items:export-ip` exige `--by=<e-mail>` de um admin com nome de pessoa (antes gravava `console`);
- ficheiros importados: `signed_by` (equidade), `approved_by` (correções do master, terminologia), `reviewer` (terminologia) e `language_reviewer` (itens e correções de idioma).

Contas com nome de papel (por exemplo "Revisor BCBA") ficam bloqueadas até terem o nome da pessoa: `php artisan staff:name <e-mail> "Nome Apelido"`. `php artisan staff:list` mostra quais. `records:recorded-by` recusa uma segunda nota de registo no mesmo registo, a não ser com `--additional`.
#### Formulário assinado de carry-overs antigos

Carry-overs gravados antes de existir a coluna `reference` (no staging, os de B-02-002 e B-03-003) não têm o formulário assinado na linha. A linha não se altera: o formulário cita-se ao lado, uma vez por carry-over, com quem o citou e quando, e a citação também não se altera nem se apaga. `pilot:evidence`, a exportação de PI e a página do item passam a mostrar "BCBA decision by …, data; signed form: … (cited later by …)". `pilot:evidence --english` mostra o `text_sha256` e o `content_hash` completos (64 caracteres).

```bash
php artisan items:carry-over-reference B-02-002 B-03-003 --reference="Flow_ExamPrep_B-02-002_B-03-003_Cited_Standards_Approve_and_Lock_SIGNED.pdf (Domain B card), signed 2026-12-17" --by=admin@exemplo.com --dry-run
php artisan pilot:evidence --domain B --english
```

### Retirar os itens de protótipo antes do piloto

Os 10 itens do banco de protótipo (`database/data/items.json`, A-01 a E-02) ficam ao lado dos itens dos lotes; o B-01 testa o mesmo que o B-01-001 (MSWO). Antes do piloto, um admin retira-os:

```bash
php artisan items:retire --prototypes --by=admin@exemplo.com --note="Prototype item replaced by batch content before the pilot." --dry-run
php artisan items:retire --prototypes --by=admin@exemplo.com --note="Prototype item replaced by batch content before the pilot."
```

A retirada vale a partir de qualquer status, fica no Status history de cada item com o admin e a nota, e mantém as respostas já dadas. Itens retirados não aparecem a candidatos nem na visão de teste da equipa, e uma importação nunca os traz de volta (o deploy continua a correr `items:import` e reporta-os como `skipped`).

### Domínio B, lote 1: importar por passo

Fonte: `Flow_ExamPrep_DomainB_Import_All_Locales_v1.xlsx` (mesmas regras do Ethics v2). Só depois de aprovado o Gate 0 técnico, um passo de cada vez, guardando a saída de cada um como evidência.

| Fase | Passo | Comando | Resultado esperado |
|---|---|---|---|
| 1 | 1 | `pilot:import --batch=domain-b --step=1` | Terminologia 50 + 110 = 160 registos, 0 duplicados |
| 1 | 2 | `pilot:import --batch=domain-b --step=2` | 8 itens novos (B-01-001 a B-03-003), `master_version` 1, `draft`, `ip_clearance` pending; chaves A2 B2 C2 D2; 32 itens no total |
| 1 | 3 | `pilot:import --batch=domain-b --step=3` | 32 registos de língua, todos `approved`, 0 `stale`; pt-BR e es-419 Americo Silva 2026-11-19; uk-UA e ru-UA Yevheniia Lobas 2026-11-20 |

Os itens ficam em `draft` e não são liberados: a liberação precisa da revisão BCBA, da revisão de equidade e do Launch Gate. O ficheiro regista a decisão de exibição "Mirror Mode" (pergunta e opções em inglês, explicação na língua escolhida); essa mudança no ecrã do candidato ainda não está feita.

## Deploy

- **Laravel Cloud** (recomendado): ver [`docs/DEPLOY-LARAVEL-CLOUD.md`](docs/DEPLOY-LARAVEL-CLOUD.md).
- **Cloudflare na frente** (DNS, HTTPS, cache de estáticos, WAF, Turnstile): ver [`docs/CLOUDFLARE.md`](docs/CLOUDFLARE.md).
- **Qualquer nuvem de contêiner** (Cloud Run, Fly.io, Render, ECS): `Dockerfile` pronto; o entrypoint roda migrations, taxonomia e importação a cada release (`RUN_MIGRATIONS=false` para desligar).

## Fora do escopo até o Gate 1

Contas de candidato, pagamentos, sugestões adaptativas, recursos de IA e simulado completo de 85 itens. A tela de resultados mostra apenas contagens brutas, sem linguagem de prontidão ou probabilidade de aprovação.

## Pendências conhecidas

- Gere e versione o `composer.lock` no primeiro `composer install`.
- A especificação de privacidade da captura de respostas (`response_time_ms`, `option_order_key`) ainda precisa ser escrita antes de expor candidatos.
- As traduções `uk-UA` e `ru-UA` da interface e dos domínios A–E são rascunhos. No domínio F, uk-UA e ru-UA estão aprovadas na revisão de língua; pt-BR e es-419 são rascunhos.
- Domínios A–E ainda não estão mapeados por tarefa; aparecem como “not mapped” na revisão.
- O nome do produto e o aviso de marca precisam ser conferidos com as diretrizes atuais de marcas do BACB.
