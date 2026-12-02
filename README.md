# 💰 Painel Financeiro · Anvora AI

Painel que eu uso no dia a dia para controlar os clientes do meu serviço de criação de sites: cobrança da criação (à vista ou parcelada), mensalidades, atrasos, lembretes e mensagens de cobrança prontas para o WhatsApp. Funciona como app no celular e envia **notificação push** todo dia com o que vence.

<p>
  <img src="docs/painel-hoje.png" width="32%" alt="Tela Hoje">
  <img src="docs/painel-clientes.png" width="32%" alt="Lista de clientes">
  <img src="docs/painel-cliente.png" width="32%" alt="Cobranças de um cliente">
</p>

<sub>Prints com clientes fictícios.</sub>

## O que o painel faz

- **Tela "Hoje":** recebido no mês, previsto, quantidade e valor em atraso, o que vence hoje e nos próximos dias, contratos terminando
- **Clientes:** valor da criação com até 12 parcelas, mensalidade com dia de vencimento, contrato de 6, 12 meses ou sem prazo, situação ativo/pausado/encerrado
- **Cobranças geradas automaticamente** a partir do contrato, com cálculo correto de fim de mês (vencimento dia 31 vira dia 28/30 quando o mês é menor)
- **Mensagens de WhatsApp** com 3 modelos editáveis (aviso antes, no dia, em atraso) e variáveis como `{nome}`, `{valor}`, `{vencimento}` e dados do Pix
- **Registro de pagamentos** com valor, data e forma (Pix, cartão, dinheiro), com opção de desfazer
- **Lembretes** com data e cliente associado
- **Notificações push** diárias via tarefa agendada (cron)

## Destaques técnicos

- **Web Push implementado do zero**, sem biblioteca: geração de chaves VAPID (curva P-256), assinatura JWT ES256 e criptografia do conteúdo `aes128gcm` conforme a **RFC 8291** usando só `openssl` do PHP
- **PWA:** manifesto e *service worker* servidos pelo próprio arquivo PHP, instalável na tela de início do celular
- **Segurança:** senha com `password_hash`, código de instalação para o primeiro acesso, proteção CSRF, **limite de tentativas** por IP e global, sessão com cookie `httponly` + `SameSite=Strict`, cabeçalhos `X-Frame-Options`, `nosniff` e `noindex`
- **Dados fora da pasta pública** e gravação com trava de arquivo (`flock`) para não corromper os dados com acessos simultâneos
- **Um único arquivo PHP**, sem dependências: basta copiar para a hospedagem

## Tecnologias

`PHP 8` · `JavaScript` · `Web Push / Service Worker` · `OpenSSL` · `cron` · armazenamento em JSON · hospedagem Hostinger

## Como rodar

```bash
php -S localhost:8000
```

Abra `http://localhost:8000/painel.php`. No primeiro acesso, informe o código definido em `CODIGO_INSTALACAO` e crie a senha.

Para as notificações diárias, agende no servidor:

```bash
php /caminho/painel.php cron
```

---

Desenvolvido por **Vitor Casarim Coutinho** com apoio de ferramentas de IA.
