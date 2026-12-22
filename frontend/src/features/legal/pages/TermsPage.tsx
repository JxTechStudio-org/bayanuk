
import { FileText, Brain, ShieldCheck } from 'lucide-react'
import { useEffect } from 'react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { Header } from '@/features/landing/components/Header'
import { Footer } from '@/features/landing/components/Footer'

const SECTIONS = [
  { key: 'service', icon: FileText },
  { key: 'aiInformation', icon: Brain },
  { key: 'responsibility', icon: ShieldCheck },
] as const

export function TermsPage() {
  const { t } = useTranslation()

  useEffect(() => {
    window.scrollTo(0, 0)
  }, [])

  return (
    <div className="flex min-h-svh flex-col">
      <Header />

      <main className="flex-1 bg-muted/30 px-5 py-12 md:py-16">
        <article className="mx-auto max-w-3xl rounded-2xl border bg-background p-6 shadow-sm md:p-10">
          <h1 className="text-3xl font-semibold text-ink">
            {t('legal.terms.title')}
          </h1>

          <div className="mt-10 space-y-8">
            {SECTIONS.map(({ key, icon: Icon }) => (
              <section key={key}>
                <div className="flex items-center gap-3">
                  <span className="grid size-10 shrink-0 place-items-center rounded-lg bg-teal/10 text-teal">
                    <Icon aria-hidden="true" className="size-5" />
                  </span>

                  <h2 className="text-lg font-semibold text-ink">
                    {t(`legal.terms.sections.${key}.title`)}
                  </h2>
                </div>

                <p className="mt-3 leading-8 text-muted-foreground">
                  {t(`legal.terms.sections.${key}.body`)}
                </p>
              </section>
            ))}
          </div>

          <p className="mt-10 rounded-lg bg-muted p-4 leading-8 text-ink">
            {t('disclaimer')}
          </p>

          <Link
            to="/privacy"
            className="mt-8 inline-block text-sm font-medium text-teal underline underline-offset-4 hover:text-ink"
          >
            {t('legal.privacy.link')}
          </Link>
        </article>
      </main>

      <Footer />
    </div>
  )
}
