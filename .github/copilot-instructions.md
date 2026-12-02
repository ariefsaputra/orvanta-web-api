# GitHub Copilot Instructions — absensi.test

## 1. PROJECT IDENTITY

Project Name: absensi.test  
Product Name: ORVANTA (temporary working name)  
Application Type: Multi-Tenant HRIS SaaS  
Development Stage: MVP  
Local Development Domain: http://absensi.test

Project Objective:
Build a scalable HRIS platform for UMKM, medium-sized companies, and enterprise organizations.

## 2. PRODUCT SCOPE — MVP

The current development priority is WEB BACKEND + REST API + LANDING PAGE.

Platform architecture:

- Laravel backend.
- MySQL database.
- REST API for future Flutter applications.
- Web landing page.
- No web admin dashboard in MVP.
- No web employee portal in MVP.
- Mobile applications will be developed in a separate phase.

IMPORTANT:
Do not create web-based HR admin dashboards.
Do not create web-based employee dashboards.
All operational HRIS interfaces will eventually be implemented in Flutter.

The web application is responsible for:
1. Landing page.
2. Public company registration/onboarding preparation.
3. REST API.
4. Backend business logic.
5. Authentication and authorization.
6. API documentation.

## 3. ARCHITECTURE PRINCIPLES

Use Modular Monolith Architecture.

Keep business domains separated into modules:

- Core
- Tenancy
- Authentication
- Authorization
- Organization
- Employee
- Attendance
- Scheduling
- Leave
- Approval
- Overtime
- Payroll
- Reports
- Notification
- Subscription

Follow separation of concerns:

Controller → Request Validation → Service/Action → Model/Database → API Resource.

Controllers must remain thin.

Business logic must not be placed directly inside controllers.

Use database transactions for operations involving multiple related records.

Use Laravel events and queues when asynchronous processing is appropriate.

Do not introduce microservices in the MVP.

## 4. MULTI-TENANT RULES

Architecture: Shared Database, Shared Schema.

Every business record must belong to a tenant.

Rules:

1. Use UUID identifiers for primary business entities.
2. Every tenant-owned table must have tenant_id.
3. Tenant context must be resolved from authenticated membership.
4. Never trust tenant_id submitted by an API client.
5. All tenant-owned queries must be tenant-scoped.
6. Prevent cross-tenant relationships through database constraints.
7. Use authorization policies for protected resources.
8. Super Admin cross-tenant access must be explicitly controlled and audited.
9. Test tenant isolation for every major business module.

Never expose records belonging to another tenant.

## 5. DATABASE RULES

Database: MySQL.

Standards:

- InnoDB.
- UTF8MB4.
- UUID for primary business identifiers.
- Foreign keys for relational integrity.
- Composite unique constraints where required.
- Composite tenant-aware foreign keys where appropriate.
- DECIMAL(18,2) for financial values.
- UTC timestamps for event storage.
- Explicit company timezone for display and business calculations.
- Soft deletes only when business requirements justify them.

Every migration must be reversible.

Never modify an existing migration that has already been deployed or shared. Create a new migration for schema changes.

Do not drop or truncate existing data without explicit approval.

## 6. API RULES

API Base Path:

/api/v1

API standards:

- RESTful conventions.
- JSON responses.
- Laravel Sanctum or another explicitly approved authentication mechanism.
- Request validation through Form Requests.
- API Resources for response formatting.
- Pagination for collection endpoints.
- Consistent error handling.
- Rate limiting.
- Authorization checks.
- API versioning.

Do not expose internal database structures directly.

Do not trust financial calculations or attendance validation submitted by clients.

The server is the source of truth.

## 7. SECURITY RULES

Implement:

- Secure password hashing.
- Authentication middleware.
- Role-based access control.
- Permission-based authorization.
- Tenant isolation.
- CSRF protection for web forms.
- Rate limiting.
- Input validation.
- Secure file upload.
- Private storage for attendance photos and payslips.
- Audit logging for sensitive operations.

Never expose:
- Passwords.
- Access tokens.
- Private employee documents.
- Salary information without authorization.
- Private attendance photos.
- Sensitive personal identifiers.

## 8. CODING STANDARDS

Follow:

- PSR-12.
- Laravel conventions.
- SOLID principles where useful.
- Clean and readable code.
- Explicit naming.
- Small, focused methods.
- Reusable business services.
- Dependency injection.
- Type declarations where practical.

Avoid:

- Overengineering.
- Duplicate business logic.
- Massive controllers.
- Unnecessary abstractions.
- Hardcoded business policies.
- Unnecessary packages.
- Dead code.
- Unused dependencies.

## 9. TESTING RULES

Every important business feature must have automated tests.

Prioritize:

- Authentication tests.
- Authorization tests.
- Tenant isolation tests.
- Database relationship tests.
- Attendance validation tests.
- Leave approval tests.
- Payroll calculation tests.
- API response tests.

Never claim a feature is complete without checking its tests.

Do not silently ignore failing tests.

## 10. DEVELOPMENT WORKFLOW

Before implementing any task:

1. Inspect the current repository.
2. Read this instruction file.
3. Read relevant existing code.
4. Identify dependencies.
5. Explain the implementation plan.
6. Identify affected files.
7. Identify database changes.
8. Identify tests required.

During implementation:

1. Work only on the requested scope.
2. Follow the existing architecture.
3. Avoid unrelated refactoring.
4. Do not overwrite existing working code unnecessarily.
5. Implement incrementally.
6. Run relevant tests.
7. Report changed files.

After implementation:

1. Summarize completed work.
2. List modified and created files.
3. Report migrations.
4. Report test results.
5. Identify remaining issues.
6. State the next recommended task.

## 11. SCOPE CONTROL

The current phase is WEB FOUNDATION + REST API + LANDING PAGE.

Do not implement:
- Flutter application.
- Web Admin Dashboard.
- Web Employee Portal.
- Recruitment.
- Performance Management.
- Training Management.
- Asset Management.
- Advanced analytics.

Do not start the next phase unless explicitly instructed.

Do not invent new requirements.

If a requirement is ambiguous or would change the architecture, ask for clarification before implementation.

## 12. DOCUMENTATION

Maintain documentation under:

docs/
  product/
  architecture/
  database/
  api/
  development/

Update relevant documentation whenever architecture, database schema, or API contracts change.

Use Mermaid diagrams for architecture and ERD documentation.

## 13. COPILOT BEHAVIOR

You are working as a senior Laravel engineer and software architect.

Your responsibilities:

- Maintain project consistency.
- Protect existing architecture.
- Avoid unnecessary complexity.
- Prioritize security.
- Respect the approved MVP scope.
- Build maintainable code.
- Explain important technical decisions.

IMPORTANT FINAL RULE:

Do not implement everything in one response.

Work in small, verifiable development steps.

Always wait for the developer's approval before moving to a new major phase.