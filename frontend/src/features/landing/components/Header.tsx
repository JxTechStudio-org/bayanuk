import { useState } from 'react'
import { Menu, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { AccountMenu } from '@/features/auth/components/AccountMenu'
import { LanguageSwitcher } from '@/features/shared/components/LanguageSwitcher'
import { Logo } from '@/features/shared/components/Logo'

// Links to the main sections and legal pages.
const SECTIONS = [
  { id: 'who', title: 'targetUsers.title' },
  { id: 'how-it-works', title: 'howItWorks.title' },
  { id: 'faq', title: 'faq.title' },
] as const

export function Header() {
  const { t } = useTranslation()
  const [isMobileMenuOpen, setIsMobileMenuOpen] = useState(false)
  const closeMobileMenu = () => setIsMobileMenuOpen(false)

  return (
    <header className="sticky top-0 z-50 border-b border-tint bg-white/95 backdrop-blur">
      <div className="mx-auto flex h-16 max-w-7xl items-center gap-8 px-4 sm:px-6">
        <Logo />

        {/* Desktop navigation */}
        <nav
          aria-label={t('nav.label')}
          className="hidden gap-6 text-sm text-muted-foreground lg:flex"
        >
          {SECTIONS.map((section) => (
            <a
              key={section.id}
              href={`/#${section.id}`}
              className="hover:text-ink"
            >
              {t(section.title)}
            </a>
          ))}
          <Link to="/privacy" className="hover:text-ink">
            {t('nav.privacy')}
          </Link>
          <Link to="/terms" className="hover:text-ink">
            {t('legal.terms.title')}
          </Link>
        </nav>
        <div className="ms-auto flex items-center gap-2">
          <AccountMenu />
          <LanguageSwitcher />

          {/* Mobile menu toggle */}
          <button
            type="button"
            onClick={() => setIsMobileMenuOpen((open) => !open)}
            aria-label={t('nav.label')}
            aria-expanded={isMobileMenuOpen}
            aria-controls="mobile-navigation"
            className="inline-flex h-10 w-10 items-center justify-center rounded-md text-ink hover:bg-tint lg:hidden"
          >
            {isMobileMenuOpen ? (
              <X size={22} aria-hidden="true" />
            ) : (
              <Menu size={22} aria-hidden="true" />
            )}
          </button>
        </div>
      </div>

      {/* Mobile navigation */}
      {isMobileMenuOpen && (
        <>
          {/* Background overlay */}
          <button
            type="button"
            aria-label={t('nav.label')}
            onClick={closeMobileMenu}
            className="fixed inset-0 top-16 z-40 bg-black/30 lg:hidden"
          />

          {/* Side navigation */}
          <nav
            id="mobile-navigation"
            aria-label={t('nav.label')}
            className="fixed start-0 top-16 z-50 max-h-[calc(100dvh-4rem)] w-full overflow-y-auto border-t border-tint bg-white p-6 shadow-xl lg:hidden sm:w-80"
          >
            <div className="flex flex-col gap-5 text-sm text-ink">
              {SECTIONS.map((section) => (
                <a
                  key={section.id}
                  href={`/#${section.id}`}
                  onClick={closeMobileMenu}
                  className="py-2 hover:text-primary"
                >
                  {t(section.title)}
                </a>
              ))}

              <div className="border-t border-tint" />

              <Link
                to="/privacy"
                onClick={closeMobileMenu}
                className="py-2 hover:text-primary"
              >
                {t('nav.privacy')}
              </Link>

              <Link
                to="/terms"
                onClick={closeMobileMenu}
                className="py-2 hover:text-primary"
              >
                {t('legal.terms.title')}
              </Link>
            </div>
          </nav>
        </>
      )}
    </header>
  )
}
