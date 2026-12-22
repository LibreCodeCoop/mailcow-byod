# Servicemailcow

**English summary.** FOSSBilling module to sell email hosting on your own [mailcow](https://mailcow.email) server, using
each customer's own domain. Requires FOSSBilling 0.8.9 or later. The interface is currently in Brazilian Portuguese only.

- Product limits for domains, mailboxes, storage and sending rate, enforced per domain.
- Domain ownership check by TXT record before anything is created in mailcow.
- Suspend, unsuspend, renew, cancel and delete are applied to mailcow. Cancelling never deletes mail.
- DNS screen with the status of each record, and optional automatic setup through Cloudflare. The token is never stored.
- One-click access to the mailcow domain administrator panel.

To install, extract the release ZIP into `modules/Servicemailcow/`, activate it under **Extensions**, and enter your mailcow
address and a read-write API key restricted to the FOSSBilling server's IP. Full documentation follows in Portuguese.

---

Módulo do FOSSBilling para vender e-mail no mailcow com o domínio do próprio cliente.
Desenvolvido e testado com FOSSBilling 0.8.9.

## Como funciona

1. O pedido ativo dá direito a N domínios, com cotas e limite de envio **por domínio**.
2. O cliente adiciona o domínio e publica o TXT `_mail-verify.<domínio>` (etapa 1).
3. Ao verificar, o módulo cria o domínio e um administrador de domínio restrito no mailcow.
4. O cliente publica e confere os registros do e-mail na área dele (etapa 2) e abre o painel do mailcow com um clique para criar caixas.

| Evento do pedido | Efeito no mailcow |
|---|---|
| Suspender ou cancelar | Desativa domínios e administrador: sem login, envio ou recebimento. Nada é apagado |
| Reativar ou renovar | Reativa tudo. A primeira cobrança de um pedido criado pela equipe chega como renovação e cria o serviço |
| Excluir | Remove domínios e administrador; é recusado se ainda houver caixas |

## Registros DNS

### Etapa 1: verificação de posse

O TXT `_mail-verify.<domínio>`, com valor `mail-verify=<token>`, é gerado pelo módulo, não pelo mailcow.
Sem ele, um cliente poderia cadastrar o domínio de outra pessoa. O domínio só é criado no mailcow
depois dessa verificação, então a chave DKIM ainda não existe nesta etapa.

### Etapa 2: registros do e-mail

A tela **Registros DNS** do mailcow não está disponível na API: ele calcula os valores a partir do
`MAILCOW_HOSTNAME` (`inc/ajax/dns_diagnostics.php`). O módulo segue a mesma regra, e só o DKIM vem da API.

| Registro | Nome | Valor | Origem |
|---|---|---|---|
| MX | `<domínio>` | `<servidor>`, prioridade 10 | Regra do mailcow; a prioridade é do módulo |
| TXT (SPF) | `<domínio>` | `v=spf1 mx ~all` | Sugestão do módulo |
| TXT (DKIM) | `<seletor>._domainkey.<domínio>` | Chave do domínio | API do mailcow |
| TXT (DMARC) | `_dmarc.<domínio>` | `v=DMARC1; p=none` | Sugestão do módulo |
| CNAME | `autodiscover.<domínio>` e `autoconfig.<domínio>` | `<servidor>` | Regra do mailcow; opcional |
| SRV | `_autodiscover._tcp.<domínio>` | `<servidor>`, prioridade 0, peso 0, porta 443 | Regra do mailcow; opcional |

- Para SPF e DMARC, o mailcow mostra só um link de ajuda, sem valor pronto.
- Se o domínio já tem um SPF, a tela sugere o mesmo registro com `mx` incluído, pois só pode existir um.
- No Cloudflare, use "Somente DNS" nos CNAMEs.
- O nome do servidor deve ter registros A/AAAA próprios. O padrão de DNS não permite que um MX aponte para
  um CNAME (RFC 2181, seção 10.3), e alguns servidores podem recusar a entrega.

### Configuração automática pelo Cloudflare (opcional)

O cliente cola um token do Cloudflare, vê a prévia e confirma. Se o domínio ainda não foi verificado, o módulo
publica o TXT de posse, espera o DNS e segue para os registros do e-mail, tudo em um passo.

- **Token:** precisa de Zona: Ler e DNS: Editar, só na zona do domínio. É usado durante a requisição e não é gravado;
  a tela pede que o cliente o apague depois.
- **MX de outro serviço:** só é trocado se o cliente marcar uma confirmação própria.
- **SPF, DKIM:** um registro existente é editado, não duplicado. Se houver mais de um, vira aviso.
- **Outros conflitos** (DMARC, autodiscover, autoconfig, SRV): o que existe é mantido.
- As mudanças vão em um lote único: o Cloudflare aplica todas ou nenhuma. Se os registros existentes mudarem depois da
  prévia, o módulo pede uma nova.
- A posse continua sendo provada pelo DNS público, não pelo token.
- O servidor do FOSSBilling precisa acessar `api.cloudflare.com`.

## Acesso ao painel com um clique

O botão **Abrir painel de e-mail** pede ao mailcow um código de uso único, válido por 30 segundos
(`add/sso/domain-admin`), e abre o painel já conectado. O acesso é o do administrador restrito daquele pedido, e só
funciona com o pedido ativo.

Esse acesso não pede a senha nem o segundo fator do mailcow: quem entra na conta do cliente no FOSSBilling entra no
painel de e-mail. Entrar com usuário e senha continua possível.

## Proteções

- Domínios que já existem no mailcow nunca são adotados nem alterados.
- Os limites vêm do produto; valores enviados pelo cliente são descartados.
- O administrador de domínio não recebe `ratelimit`, `alias_domains`, `unlimited_quota`, `extend_sender_acl` nem relayhost.
- Depois de um HTTP 401 o módulo para de chamar a API por 15 minutos, para o fail2ban não banir o IP.

## Instalação

1. Extraia o ZIP da versão em `modules/Servicemailcow/` do FOSSBilling. O `manifest.json` deve ficar direto nessa pasta.
2. No mailcow, crie uma chave de API de leitura e escrita, liberada só para o IP do FOSSBilling.
3. No mailcow, confira a cota do modelo de caixa **Default**. Se for 0 (ilimitada), o cliente recebe "Cota ilimitada
   proibida pela ACL" ao criar caixas com o valor sugerido. O modelo vale para o servidor inteiro.
4. Em **Extensões**, ative o módulo e preencha a configuração. Inclua seus próprios domínios em **Domínios reservados**.
5. Crie um produto do tipo **Mailcow** e defina os limites.

Para atualizar, faça uma cópia da pasta e substitua os arquivos: o FOSSBilling 0.8.9 não atualiza extensões pelo painel.

## Gerar uma versão

1. Mude `version` em `Servicemailcow/manifest.json`, registre em `CHANGELOG.md` e faça o commit.
2. Rode `./build.sh`. O ZIP sai em `dist/`.

## Limitações

- Não há limite de envio ou armazenamento somado por cliente, só por domínio.
- Sem a opção de reiniciar o SOGo, um domínio novo só abre no webmail após o próximo reinício dele. Quem tentar
  antes recebe "Unauthorized", e a recusa ainda pode ficar alguns minutos em cache depois do reinício.
- Depois de mudar os limites de um pedido, use **Reaplicar limites**. O mailcow recusa valores abaixo do que já está em uso.
- A posse do domínio é conferida só na ativação.
- A tela de DNS não mostra os registros de MTA-STS nem os SRV de portas fora do padrão.

## Testes

```sh
composer install && composer test   # unitários
tests/Integration/run.sh            # FOSSBilling real, com mailcow e DNS falsos (requer Docker)
```

O teste de integração também clica na tela do cliente, se houver Chrome ou Chromium e Node instalados.

## Licença

AGPL-3.0-or-later. Veja `LICENSE`.
