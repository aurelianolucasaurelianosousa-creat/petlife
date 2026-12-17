# 🐾 PetLife

**PetLife** é uma aplicação web que combina organização de tarefas, gerenciamento de rotina e gamificação por meio de animais de estimação virtuais.

O objetivo é ajudar os usuários a desenvolver hábitos de organização e produtividade enquanto cuidam de seus pets virtuais. A conclusão de tarefas gera recompensas que podem ser utilizadas para atender às necessidades dos animais.

## 🎯 Objetivo do projeto

Desenvolver uma aplicação que incentive a organização pessoal e a realização de atividades diárias por meio de uma experiência interativa e gamificada.

## ✨ Funcionalidades

### 👤 Gerenciamento de usuários
- Cadastro e autenticação de usuários.
- Login e logout.
- Recuperação de senha.
- Gerenciamento de perfil.
- Verificação de e-mail.

### 🐶 Gerenciamento de pets
- Cadastro de animais virtuais.
- Personalização do nome e das informações do pet.
- Adição de imagem.
- Arquivamento e restauração de animais.
- Exclusão permanente.

### 📋 Gerenciamento de tarefas
- Criação, edição e conclusão de tarefas.
- Cancelamento de tarefas.
- Organização por data e horário.
- Associação de tarefas aos pets.
- Suporte a tarefas recorrentes.

### 🎮 Gamificação e recompensas
- Sistema de necessidades dos pets.
- Controle de fome, sede e felicidade.
- Alteração de humor conforme a felicidade.
- Recompensas pela conclusão de tarefas.
- Inventário de alimentos e água.
- Utilização de itens para recuperar as necessidades dos animais.

### ⏱️ Foco e produtividade
- Sessões de foco com durações predefinidas.
- Categorias de estudo, trabalho e lazer.
- Associação opcional entre sessões de foco e tarefas.
- Acompanhamento de sequência de dias de foco.

### 📊 Acompanhamento de progresso
- Indicadores de tarefas concluídas.
- Acompanhamento de tarefas pendentes e atrasadas.
- Histórico de atividades.
- Filtros por período e animal.
- Taxa de conclusão de tarefas.

### 🏆 Desenvolvimento dos pets
- Registro de marcos importantes.
- Histórico de desenvolvimento dos animais.

### 🎨 Interface
- Interface responsiva.
- Tema claro e escuro.
- Navegação com Vue.js e Inertia.js.

## 🛠️ Tecnologias utilizadas

### Backend
- PHP
- Laravel
- MySQL

### Frontend
- Vue.js
- Inertia.js
- JavaScript
- Tailwind CSS
- Vite

### Testes
- PHPUnit / Pest
- Vitest

### Ferramentas
- Composer
- Node.js
- NPM
- Git e GitHub

## 📋 Requisitos

Para executar o projeto localmente, é necessário ter:

- PHP 8.3 ou superior.
- Composer.
- MySQL 8 ou compatível.
- Node.js e NPM.
- Git.

## 🚀 Instalação

### 1. Clone o repositório

```bash
git clone https://github.com/emanuel-backend/petlife.git
```

### 2. Entre na pasta do projeto

```bash
cd petlife
```

### 3. Instale as dependências do PHP

```bash
composer install
```

### 4. Instale as dependências do frontend

```bash
npm install
```

### 5. Configure o ambiente

Copie o arquivo de configuração:

```bash
cp .env.example .env
```

Gere a chave da aplicação:

```bash
php artisan key:generate
```

### 6. Configure o banco de daO terminal está aguardando autenticação do sudo. Digite a senha diretamente no prompt do terminal — não a envie aqui. Quando terminar, avise para eu continuar: verificar o schdos

Crie um banco de dados MySQL chamado `petlife`.

Em seguida, configure as informações de conexão no arquivo `.env`:

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=petlife
DB_USERNAME=seu_usuario
DB_PASSWORD=sua_senha
```

Substitua os campos de usuário e senha pelas credenciais do seu MySQL.

### 7. Execute as migrations

```bash
php artisan migrate
```

### 8. Execute o projeto

Abra dois terminais na pasta do projeto.

**Terminal 1 — Backend:**

```bash
php artisan serve
```

**Terminal 2 — Frontend:**

```bash
npm run dev
```

Acesse a aplicação pelo endereço:

```text
http://localhost:8000
```

## 🧪 Testes

Para executar os testes automatizados do backend:

```bash
php artisan test
```

Para executar os testes do frontend:

```bash
npm test -- --run
```

## 📁 Organização do projeto

O backend utiliza uma organização modular para separar responsabilidades e facilitar a manutenção.

Principais diretórios:

```text
app/
├── Modules/
│   ├── Focus/
│   ├── Pets/
│   ├── Progress/
│   └── Tasks/
├── Models/
└── Providers/

resources/
└── js/
    ├── Components/
    ├── Layouts/
    └── Pages/

database/
├── factories/
├── migrations/
└── seeders/

tests/
├── Feature/
└── Frontend/
```

## 💡 Proposta do PetLife

O PetLife busca transformar a organização da rotina em uma experiência mais motivadora.

Em vez de utilizar apenas listas tradicionais de tarefas, o usuário acompanha seu progresso e recebe recompensas que contribuem para o cuidado do seu animal virtual.

A proposta é unir produtividade, organização e gamificação em uma única aplicação.

## 👨‍💻 Autores

**Emanuel Santos da Silva**
**Lucas Aureliano Sousa**


Projeto desenvolvido para fins educacionais e de aprimoramento de conhecimentos em desenvolvimento web.
